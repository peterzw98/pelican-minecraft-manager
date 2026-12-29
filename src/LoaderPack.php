<?php

namespace MinecraftManager;

use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use RuntimeException;

final class LoaderPack
{
    private const MAX_FILES = 12000;

    /** Client content, saves and folders that belong to the server software or the panel. */
    private const SKIPPED = ['shaderpacks', 'resourcepacks', 'screenshots', 'saves', 'journeymap', 'libraries', 'versions', 'plugins', 'logs', 'crash-reports', 'debug', 'cache', 'backups', '__macosx'];

    /** Whether a pack file is installed. Files next to the server jar, hidden folders and worlds are never touched. */
    public static function wanted(string $path): bool
    {
        if (strlen($path) > 230 || !mb_check_encoding($path, 'UTF-8') || preg_match('~[\x00-\x1f\\\\:*?"<>|]|(?:^|/)\.{1,2}(?:/|$)|//|^/|/$~', $path)) {
            throw new Problem('pack_path');
        }
        $folder = explode('/', $path)[0];

        return str_contains($path, '/') && !str_starts_with($folder, '.') && !str_starts_with($folder, 'world')
            && !in_array(strtolower($folder), self::SKIPPED, true);
    }

    /**
     * @param  array<string, int>  $entries  Sizes of the files inside the archive
     * @return array{game: string, build: string, files: array<string, array>}
     */
    public static function manifest(array $index, array $entries, string $kind): array
    {
        $loader = LoaderProfiles::KINDS[$kind]['pack'] ?? null;
        $needs = $index['dependencies'] ?? null;
        if (($index['game'] ?? null) !== 'minecraft' || ($index['formatVersion'] ?? null) !== 1 || !is_array($needs)
            || !is_array($index['files'] ?? null)) {
            throw new Problem('manifest');
        }
        if (!$loader || !is_string($needs[$loader] ?? null) || count($needs) !== 2 || !LoaderProfiles::valid($needs['minecraft'] ?? null)) {
            throw new Problem('pack_software', ['needs' => implode(', ', array_map(fn ($name, $version) => "$name $version", array_keys($needs), $needs))]);
        }

        $files = [];
        foreach ($index['files'] as $entry) {
            $path = $entry['path'] ?? '';
            if (!is_string($path)) {
                throw new Problem('pack_path');
            }
            if (!self::wanted($path) || ($entry['env']['server'] ?? 'required') === 'unsupported') {
                continue;
            }
            $urls = array_filter((array) ($entry['downloads'] ?? []), fn ($url) => is_string($url)
                && preg_match('~\Ahttps://cdn\.modrinth\.com/data/[A-Za-z0-9]{8}/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\z~', $url));
            $size = $entry['fileSize'] ?? null;
            $hash = $entry['hashes']['sha512'] ?? '';
            if (!$urls) {
                throw new Problem('pack_source', ['file' => basename($path)]);
            }
            if (!is_int($size) || $size < 1 || $size > Plan::MAX_FILE || !is_string($hash) || !preg_match('/\A[a-f0-9]{128}\z/', $hash) || isset($files[$path])) {
                throw new Problem('file_unusable', ['file' => basename($path)]);
            }
            $files[$path] = ['url' => reset($urls)] + compact('hash', 'size');
        }

        $layers = ['server-overrides/' => [], 'overrides/' => []];
        foreach ($entries as $name => $size) {
            foreach (array_keys($layers) as $prefix) {
                if (str_starts_with($name, $prefix) && self::wanted($path = substr($name, strlen($prefix)))) {
                    if ($size > Plan::MAX_FILE) {
                        throw new Problem('file_large', ['file' => basename($path)]);
                    }
                    $layers[$prefix][$path] = ['entry' => $name, 'size' => $size];
                }
            }
        }
        return ['game' => $needs['minecraft'], 'build' => Versions::safe($needs['minecraft'], $needs[$loader]), 'files' => self::bounded($files + $layers['server-overrides/'] + $layers['overrides/'])];
    }

    /** @return array{game: string, build: string} Software a CurseForge pack was made for */
    private static function software(array $index, string $kind): array
    {
        $game = $index['minecraft']['version'] ?? null;
        $loaders = array_filter((array) ($index['minecraft']['modLoaders'] ?? []), fn ($loader) => ($loader['primary'] ?? false) === true);
        $loader = reset($loaders)['id'] ?? null;
        if (!LoaderProfiles::valid($game) || !is_string($loader)) {
            throw new Problem('manifest');
        }
        if (str_starts_with($loader, "$kind-") && !preg_match('/-\d[\d.]*\z/', $loader)) {
            throw new Problem('software_build', ['name' => LoaderProfiles::KINDS[$kind]['name'], 'build' => substr($loader, strlen($kind) + 1), 'game' => $game]);
        }
        if (!preg_match('/\A([a-z]+)-(\d[\d.]*)\z/', $loader, $match) || $match[1] !== $kind || !isset(LoaderProfiles::KINDS[$kind]['pack'])) {
            throw new Problem('pack_software', ['needs' => "$loader, minecraft $game"]);
        }

        return ['game' => $game, 'build' => Versions::safe($game, $match[2])];
    }

    /**
     * Mods and settings of a client pack whose author offers no usable server pack.
     *
     * @param  array  $index  manifest.json of the client pack
     * @param  array<string, int>  $entries  Sizes of the files inside the client pack
     */
    private static function clientPack(array $index, array $entries, string $kind): array
    {
        $software = self::software($index, $kind);
        $mods = app(CurseForge::class)->mods((array) ($index['files'] ?? []));
        $prefix = (is_string($index['overrides'] ?? null) ? $index['overrides'] : 'overrides').'/';
        $files = [];
        foreach ($entries as $name => $size) {
            if (str_starts_with($name, $prefix) && self::wanted($path = substr($name, strlen($prefix)))) {
                if ($size > Plan::MAX_FILE) {
                    throw new Problem('file_large', ['file' => basename($path)]);
                }
                $files[$path] = ['entry' => $name, 'size' => $size];
            }
        }

        return $software + ['files' => self::bounded($mods['files'] + $files), 'projects' => $mods['projects'], 'client' => $mods['skipped']];
    }

    /**
     * Server packs are plain archives of a server folder. The client pack tells which software they were made for.
     *
     * @param  array  $index  manifest.json of the client pack
     * @param  array<string, int>  $entries  Sizes of the files inside the server pack
     * @return array{game: string, build: string, files: array<string, array>}
     */
    public static function serverPack(array $index, array $entries, string $kind): array
    {
        ['game' => $game, 'build' => $build] = self::software($index, $kind);
        $entries = array_filter($entries, fn ($name) => !str_starts_with($name, '__MACOSX/'), ARRAY_FILTER_USE_KEY);
        // Some authors pack the server folder itself instead of its contents.
        $roots = array_unique(array_map(fn ($name) => strstr($name, '/', true), array_keys($entries)));
        $prefix = count($roots) === 1 && !in_array(reset($roots), [false, 'mods'], true) ? reset($roots).'/' : '';
        $files = [];
        foreach ($entries as $name => $size) {
            if (self::wanted($path = substr($name, strlen($prefix)))) {
                if ($size > Plan::MAX_FILE) {
                    throw new Problem('file_large', ['file' => basename($path)]);
                }
                $files[$path] = ['entry' => $name, 'size' => $size];
            }
        }
        // Such packages hold only the installer or a mod that loads the others.
        if (!self::mods($files) || count(self::mods($files)) * 4 < count((array) ($index['files'] ?? []))) {
            throw new Problem('pack_installer');
        }

        return ['game' => $game, 'build' => $build, 'files' => self::bounded($files)];
    }

    private static function bounded(array $files): array
    {
        if (!$files || count($files) > self::MAX_FILES || array_sum(array_column($files, 'size')) > Plan::MAX_TOTAL
            || count(array_unique(array_map(mb_strtolower(...), array_keys($files)))) !== count($files)) {
            throw new Problem('pack_size');
        }

        return $files;
    }

    /** Adds the checksums of the files inside the archive. Returns null if the download has to continue. */
    public static function complete(array $pack, float $until): ?array
    {
        if (!isset($pack['archive'])) {
            return $pack;
        }
        $path = Download::file($pack['archive'], $until);
        if ($path === null) {
            return null;
        }
        $zip = Files::open($path);
        foreach ($pack['files'] as &$file) {
            if (!isset($file['entry']) || isset($file['hash'])) {
                continue;
            }
            $stream = $zip->getStream($file['entry']);
            $hash = hash_init('sha512');
            if (!$stream || hash_update_stream($hash, $stream, $file['size'] + 1) !== $file['size']) {
                throw new RuntimeException('Archive differs from its listing');
            }
            $file['hash'] = hash_final($hash);
        }

        return $pack;
    }

    /** Software the pack was made for. If the server cannot get it, reading the pack refuses it with an explanation. */
    private static function kind(array $index, array $kinds): string
    {
        $loaders = array_map(fn ($loader) => explode('-', (string) ($loader['id'] ?? ''))[0], (array) ($index['minecraft']['modLoaders'] ?? []));
        foreach ($kinds as $kind) {
            if (isset($index['dependencies'][LoaderProfiles::KINDS[$kind]['pack']]) || in_array($kind, $loaders, true)) {
                return $kind;
            }
        }

        return $kinds[0];
    }

    /** Newest release that fits the server. A server with a world never goes back to an older Minecraft version. */
    private static function release(array $releases, string $id, array $kinds, ?string $game, ?string $world): ?array
    {
        $fitting = [];
        foreach ($releases as $release) {
            $games = array_filter((array) ($release['game_versions'] ?? []), LoaderProfiles::valid(...));
            if (!Plan::validId($release['id'] ?? null) || ($release['project_id'] ?? null) !== $id || ($release['version_type'] ?? null) !== 'release'
                || !array_intersect($kinds, $release['loaders'] ?? []) || !$games) {
                continue;
            }
            if ($world === null || in_array($game, $games, true)) {
                return $release;
            }
            if (array_filter($games, fn ($candidate) => version_compare($candidate, $world, '>='))) {
                $fitting[] = $release;
            }
        }

        return $fitting[0] ?? null;
    }

    public static function preview(Server $server, User $user, string $reference, bool $remove = false): array
    {
        $plan = Operations::basePlan($server, $user, 'loader-pack');
        $kinds = LoaderProfiles::packs($server);
        if (!$kinds) {
            throw new Problem('pack_kinds');
        }
        $current = LoaderProfiles::kind($server);
        // Another kind of software starts with a new world. What the server had is set aside.
        $aside = null;
        if ($kinds !== [$current]) {
            if (!Operations::permitted($server, $user, software: true)) {
                throw new Problem('permission');
            }
            // A failed change would install the newest version, which converts the old world for good.
            if ($plan['game'] === null && ($world = RuntimeSwitch::world($server, '0')) !== null) {
                throw new Problem('world_latest', ['world' => $world === '0' ? '?' : $world]);
            }
            $aside = ['folder' => "old-$current-".now()->format('Ymd-His'), 'folders' => RuntimeSwitch::leftovers($server)];
        }
        $before = $after = Operations::inventory($server->uuid);
        $loaderBefore = Operations::loaderPack($server->uuid);
        $loaderAfter = $runtime = null;
        // A pack from before the software was changed elsewhere is set aside like everything else.
        $installed = $aside ? null : $loaderBefore;
        if ($remove && !$installed) {
            throw new Problem('pack_none');
        }
        if (!$remove) {
            if (!Plan::validId($reference) || ($installed && $installed['id'] !== $reference)) {
                throw new Problem('pack_other');
            }
            $world = $aside ? null : RuntimeSwitch::world($server, $plan['game']);
            $release = null;
            $pick = function (array $releases) use ($reference, &$kinds, $plan, $world, $installed, &$release): array {
                $release = self::release($releases, $reference, $kinds, $plan['game'], $world);
                if (!$release) {
                    throw new Problem($world === null ? 'pack_release' : 'pack_release_world', ['world' => $world]);
                }
                if (($installed['version'] ?? null) === $release['id']) {
                    throw new Problem('pack_current');
                }

                return $release;
            };
            $first = null;
            while (true) {
                try {
                    $loaderAfter = CurseForge::owns($reference) ? self::fromCurseForge($reference, $kinds, $pick) : self::fromModrinth($reference, $kinds, $pick);
                    ['kind' => $kind, 'game' => $game, 'build' => $build] = $loaderAfter;
                    unset($loaderAfter['kind'], $loaderAfter['game'], $loaderAfter['build']);
                    if (!LoaderProfiles::KINDS[$kind]['build']) {
                        if (version_compare($build, Versions::quiltLoader(), '>')) {
                            throw new Problem('software_build', ['name' => LoaderProfiles::KINDS[$kind]['name'], 'build' => $build, 'game' => $game]);
                        }
                        // An installed loader may be older than the pack needs, and only a new installation updates it.
                        $build = null;
                    }
                    if ($aside || $game !== $plan['game'] || $build !== LoaderProfiles::version($server)) {
                        $build ??= '';
                        $runtime = RuntimeSwitch::runtime($server, $kind, $game, $build, (bool) $aside);
                        if (!Operations::permitted($server, $user, software: true)) {
                            throw new Problem('permission');
                        }
                        $after = $aside ? [] : ($game === $plan['game'] ? $before : Operations::migrate($before, $game, $kind));
                        Java::check($after, $runtime['image'], LoaderProfiles::KINDS[$kind]['catalog'], true);
                    }
                    break;
                } catch (Problem $e) {
                    $first ??= $e;
                    // The pack may also exist for other software this server can get.
                    $kinds = array_values(array_diff($kinds, $release['loaders'] ?? $kinds));
                    if (!$kinds || !in_array($e->data()['key'], ['pack_software', 'software_game', 'software_build', 'pack_source'], true)) {
                        throw $first;
                    }
                }
            }
            Operations::checkSpace($server, array_sum(array_column($loaderAfter['files'], 'size')) - array_sum(array_column($installed['files'] ?? [], 'size')));
        }
        if (!$aside) {
            self::rejectDuplicates($server, $after, $loaderBefore, $loaderAfter);
        }

        return $plan + compact('before', 'after', 'loaderBefore', 'loaderAfter')
            + ($aside ? ['aside' => $aside] : []) + ($runtime ? ['runtime' => $runtime, 'previous' => RuntimeSwitch::snapshot($server)] : []);
    }

    /** Newest release of a pack for one of these kinds of software, for a server that does not exist yet. */
    public static function newest(string $reference, array $kinds): array
    {
        $release = null;
        $pick = function (array $releases) use ($reference, &$kinds, &$release): array {
            return $release = self::release($releases, $reference, $kinds, null, null) ?? throw new Problem('pack_release');
        };
        $first = null;
        while (true) {
            try {
                $pack = CurseForge::owns($reference) ? self::fromCurseForge($reference, $kinds, $pick) : self::fromModrinth($reference, $kinds, $pick);
                if (!LoaderProfiles::KINDS[$pack['kind']]['build']) {
                    if (version_compare($pack['build'], Versions::quiltLoader(), '>')) {
                        throw new Problem('software_build', ['name' => LoaderProfiles::KINDS[$pack['kind']]['name'], 'build' => $pack['build'], 'game' => $pack['game']]);
                    }
                    $pack['build'] = '';
                }
                Versions::check($pack['kind'], $pack['game'], $pack['build']);

                return $pack;
            } catch (Problem $e) {
                $first ??= $e;
                // The pack may also exist for other software.
                $kinds = array_values(array_diff($kinds, $release['loaders'] ?? $kinds));
                if (!$kinds || !in_array($e->data()['key'], ['pack_software', 'software_game', 'software_build', 'pack_source'], true)) {
                    throw $first;
                }
            }
        }
    }

    private static function fromModrinth(string $id, array $kinds, callable $pick): array
    {
        $catalog = app(Modrinth::class);
        $project = $catalog->get("project/$id", []);
        if (($project['id'] ?? null) !== $id || ($project['project_type'] ?? null) !== 'modpack') {
            throw new Problem('project_unknown');
        }
        $release = $pick($catalog->get("project/$id/version", ['loaders' => json_encode($kinds)]));
        $files = array_values(array_filter($release['files'] ?? [], fn ($file) => ($file['primary'] ?? false) === true));
        $archive = ['url' => $files[0]['url'] ?? '', 'size' => $files[0]['size'] ?? 0, 'hash' => $files[0]['hashes']['sha512'] ?? ''];
        if (count($files) !== 1 || !preg_match("~\Ahttps://cdn\.modrinth\.com/data/$id/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\.mrpack\z~", $archive['url'])
            || !is_int($archive['size']) || $archive['size'] < 100 || $archive['size'] > Plan::MAX_TOTAL || !preg_match('/\A[a-f0-9]{128}\z/', $archive['hash'])) {
            throw new Problem('pack_archive');
        }
        ['manifest' => $index, 'entries' => $entries] = Download::contents($archive['url'], $archive['size']);
        $kind = self::kind($index, $kinds);

        return ['id' => $id, 'version' => $release['id'], 'title' => (string) $project['title'], 'number' => (string) $release['version_number'],
            'archive' => $archive, 'kind' => $kind] + self::manifest($index, $entries, $kind);
    }

    private static function fromCurseForge(string $id, array $kinds, callable $pick): array
    {
        $catalog = app(CurseForge::class);
        $project = $catalog->project($id, 'modpack');
        $release = $pick($catalog->packs($id, $kinds));
        $client = CurseForge::archive($release);
        ['manifest' => $index, 'entries' => $entries] = Download::contents($client['url'], $client['size'], 'manifest.json');
        $kind = self::kind($index, $kinds);
        $pack = ['id' => $id, 'version' => $release['id'], 'title' => $project['name'], 'number' => $release['version_number'], 'kind' => $kind];
        if ($release['server'] === null) {
            return $pack + ['archive' => $client] + self::clientPack($index, $entries, $kind);
        }
        $archive = CurseForge::archive($catalog->file($id, $release['server']));
        try {
            $contents = self::serverPack($index, Download::contents($archive['url'], $archive['size'], null)['entries'], $kind);
        } catch (Problem $e) {
            if ($e->data()['key'] !== 'pack_installer') {
                throw $e;
            }

            return $pack + ['archive' => $client] + self::clientPack($index, $entries, $kind);
        }

        return $pack + ['archive' => $archive,
            'projects' => array_map(fn ($project) => "cf-$project", array_values(array_filter(array_column((array) ($index['files'] ?? []), 'projectID'), is_int(...))))]
            + $contents;
    }

    /** Names of the mods a pack brings along. */
    public static function mods(array $files): array
    {
        return array_map(basename(...), array_filter(array_map(strval(...), array_keys($files)), fn ($path) => preg_match('~\Amods/[^/]+\.jar\z~i', $path)));
    }

    /** Pack whose mods are really in the folder. A partly missing pack stays unchanged. */
    public static function present(array $names, ?array $current, iterable $known): ?array
    {
        $packs = (function () use ($current, $known) {
            yield $current;
            yield from $known;
        })();
        foreach ($packs as $pack) {
            if ($pack && self::mods($pack['files']) && !array_diff(self::mods($pack['files']), $names)) {
                return $pack;
            }
        }

        return $current && array_intersect(self::mods($current['files']), $names) ? $current : null;
    }

    /** @return string[] Projects that belong to a pack. */
    public static function projects(?array $pack): array
    {
        return array_values(array_filter([...$pack['projects'] ?? [], ...array_map(
            fn ($file) => preg_match('~/data/([A-Za-z0-9]{8})/~', $file['url'] ?? '', $match) ? $match[1] : null, array_values($pack['files'] ?? []))]));
    }

    /** Mods the owner added stay untouched, but must not be installed a second time. */
    private static function rejectDuplicates(Server $server, array $inventory, ?array $before, ?array $after): void
    {
        $projects = self::projects($after);
        [$before, $after] = [$before['files'] ?? [], $after['files'] ?? []];
        foreach ($inventory as $id => $file) {
            if (in_array((string) $id, $projects, true) || ($file['enabled'] && Paper::duplicate(self::mods($after), Plan::names($file)))) {
                throw new Problem('pack_duplicate', ['name' => $file['title']]);
            }
        }
        $added = array_diff(self::mods($after), self::mods($before));
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!$added || !collect($fs->getDirectory('/'))->contains('name', 'mods')) {
            return;
        }
        $own = array_diff(Paper::jars($fs->getDirectory('/mods')), self::mods($before), array_map(Plan::filename(...), $inventory));
        if ($jar = Paper::duplicate($own, $added)) {
            throw new Problem('own_file', ['file' => $jar, 'folder' => 'mods']);
        }
    }
}
