<?php

namespace MinecraftManager;

use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use DomainException;
use RuntimeException;

final class LoaderPack
{
    private const MAX_FILES = 6000;

    /** Client content, saves and folders that belong to the server software or the panel. */
    private const SKIPPED = ['shaderpacks', 'resourcepacks', 'screenshots', 'saves', 'journeymap', 'libraries', 'versions', 'plugins', 'logs', 'crash-reports', 'debug', 'cache', 'backups'];

    /** Whether a pack file is installed. Files next to the server jar, hidden folders and worlds are never touched. */
    public static function wanted(string $path): bool
    {
        if (strlen($path) > 230 || preg_match('~[\x00-\x1f\\\\:*?"<>|]|(?:^|/)\.{1,2}(?:/|$)|//|^/|/$~', $path)) {
            throw new DomainException('Das Pack enthält einen ungültigen Dateipfad.');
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
            throw new DomainException('Das Pack enthält kein gültiges Manifest.');
        }
        if (!$loader || !is_string($needs[$loader] ?? null) || count($needs) !== 2 || !LoaderProfiles::valid($needs['minecraft'] ?? null)) {
            throw new DomainException('Dieses Pack braucht eine andere Software: '.implode(', ', array_map(fn ($name, $version) => "$name $version", array_keys($needs), $needs)).'.');
        }

        $files = [];
        foreach ($index['files'] as $entry) {
            $path = $entry['path'] ?? '';
            if (!is_string($path)) {
                throw new DomainException('Das Pack enthält einen ungültigen Dateipfad.');
            }
            if (!self::wanted($path) || ($entry['env']['server'] ?? 'required') === 'unsupported') {
                continue;
            }
            $urls = array_filter((array) ($entry['downloads'] ?? []), fn ($url) => is_string($url)
                && preg_match('~\Ahttps://cdn\.modrinth\.com/data/[A-Za-z0-9]{8}/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\z~', $url));
            $size = $entry['fileSize'] ?? null;
            $hash = $entry['hashes']['sha512'] ?? '';
            if (!$urls) {
                throw new DomainException(basename($path).' liegt nicht bei Modrinth. Packs mit fremden Downloadquellen werden nicht unterstützt.');
            }
            if (!is_int($size) || $size < 1 || $size > Plan::MAX_FILE || !is_string($hash) || !preg_match('/\A[a-f0-9]{128}\z/', $hash) || isset($files[$path])) {
                throw new DomainException(basename($path).' ist zu groß oder hat keine gültige Prüfsumme.');
            }
            $files[$path] = ['url' => reset($urls)] + compact('hash', 'size');
        }

        $layers = ['server-overrides/' => [], 'overrides/' => []];
        foreach ($entries as $name => $size) {
            foreach (array_keys($layers) as $prefix) {
                if (str_starts_with($name, $prefix) && self::wanted($path = substr($name, strlen($prefix)))) {
                    if ($size > Plan::MAX_FILE) {
                        throw new DomainException(basename($path).' ist zu groß.');
                    }
                    $layers[$prefix][$path] = ['entry' => $name, 'size' => $size];
                }
            }
        }
        $files += $layers['server-overrides/'] + $layers['overrides/'];
        if (!$files || count($files) > self::MAX_FILES || array_sum(array_column($files, 'size')) > Plan::MAX_TOTAL
            || count(array_unique(array_map(mb_strtolower(...), array_keys($files)))) !== count($files)) {
            throw new DomainException('Das Pack ist leer, zu groß oder enthält doppelte Dateinamen.');
        }

        return ['game' => $needs['minecraft'], 'build' => $needs[$loader], 'files' => $files];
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

    /** Newest release that fits the server. A server with a world never goes back to an older Minecraft version. */
    private static function release(array $releases, string $id, string $kind, ?string $game, ?string $world): ?array
    {
        $fitting = [];
        foreach ($releases as $release) {
            $games = array_filter((array) ($release['game_versions'] ?? []), LoaderProfiles::valid(...));
            if (!Plan::validId($release['id'] ?? null) || ($release['project_id'] ?? null) !== $id || ($release['version_type'] ?? null) !== 'release'
                || !in_array(LoaderProfiles::KINDS[$kind]['catalog'], $release['loaders'] ?? [], true) || !$games) {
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
        $kind = LoaderProfiles::kind($server);
        if (!LoaderProfiles::packs($server)) {
            throw new DomainException('Modpacks gibt es nur für Fabric, Forge und NeoForge.');
        }
        $before = $after = Operations::inventory($server->uuid);
        $loaderBefore = Operations::loaderPack($server->uuid);
        $loaderAfter = $runtime = null;
        if ($remove && !$loaderBefore) {
            throw new DomainException('Kein Modpack installiert.');
        }
        if (!$remove) {
            $catalog = app(Modrinth::class);
            $project = Plan::validId($reference) ? $catalog->get("project/$reference", []) : [];
            if (($project['id'] ?? null) !== $reference || ($project['project_type'] ?? null) !== 'modpack'
                || ($loaderBefore && $loaderBefore['id'] !== $reference)) {
                throw new DomainException('Es ist bereits ein anderes Modpack installiert. Entferne es zuerst.');
            }
            $world = RuntimeSwitch::world($server, $plan['game']);
            $release = self::release($catalog->get("project/$reference/version", ['loaders' => json_encode([$kind])]), $reference, $kind,
                $plan['game'], $world);
            if (!$release) {
                throw new DomainException('Dieses Modpack hat keine stabile Version, die zu diesem Server passt.'.($world === null ? '' : " Die Welt wurde mit Minecraft $world gespeichert und lässt sich nicht mit älteren Versionen öffnen. Nutze für das Modpack einen Server ohne Welt."));
            }
            if (($loaderBefore['version'] ?? null) === $release['id']) {
                throw new DomainException('Dieses Modpack ist aktuell.');
            }
            $files = array_values(array_filter($release['files'] ?? [], fn ($file) => ($file['primary'] ?? false) === true));
            $archive = ['url' => $files[0]['url'] ?? '', 'size' => $files[0]['size'] ?? 0, 'hash' => $files[0]['hashes']['sha512'] ?? ''];
            if (count($files) !== 1 || !preg_match("~\Ahttps://cdn\.modrinth\.com/data/$reference/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\.mrpack\z~", $archive['url'])
                || !is_int($archive['size']) || $archive['size'] < 100 || $archive['size'] > Plan::MAX_TOTAL || !preg_match('/\A[a-f0-9]{128}\z/', $archive['hash'])) {
                throw new DomainException('Das Pack-Archiv ist zu groß oder hat keine gültige Prüfsumme.');
            }
            ['manifest' => $index, 'entries' => $entries] = Download::contents($archive['url'], $archive['size']);
            ['game' => $game, 'build' => $build, 'files' => $contents] = self::manifest($index, $entries, $kind);
            $loaderAfter = ['id' => $reference, 'version' => $release['id'], 'title' => (string) $project['title'],
                'number' => (string) $release['version_number'], 'archive' => $archive, 'files' => $contents];
            if ($game !== $plan['game'] || $build !== LoaderProfiles::version($server)) {
                $runtime = RuntimeSwitch::runtime($server, $kind, $game, $build);
                $after = $game === $plan['game'] ? $before : Operations::migrate($before, $game, $kind);
            }
            Operations::checkSpace($server, array_sum(array_column($contents, 'size')) - array_sum(array_column($loaderBefore['files'] ?? [], 'size')));
        }
        self::rejectDuplicates($server, $after, $loaderBefore['files'] ?? [], $loaderAfter['files'] ?? []);

        return $plan + compact('before', 'after', 'loaderBefore', 'loaderAfter')
            + ($runtime ? ['runtime' => $runtime, 'previous' => RuntimeSwitch::snapshot($server)] : []);
    }

    /** Names of the mods a pack brings along. */
    public static function mods(array $files): array
    {
        return array_map(basename(...), array_filter(array_map(strval(...), array_keys($files)), fn ($path) => preg_match('~\Amods/[^/]+\.jar\z~i', $path)));
    }

    /** Pack whose mods are really in the folder. A partly missing pack stays unchanged. */
    public static function present(array $names, ?array $current, array $known): ?array
    {
        foreach (array_filter([$current, ...$known]) as $pack) {
            if (self::mods($pack['files']) && !array_diff(self::mods($pack['files']), $names)) {
                return $pack;
            }
        }

        return $current && array_intersect(self::mods($current['files']), $names) ? $current : null;
    }

    /** @return string[] Modrinth project IDs of the downloaded pack files. */
    public static function projects(array $files): array
    {
        return array_values(array_filter(array_map(
            fn ($file) => preg_match('~/data/([A-Za-z0-9]{8})/~', $file['url'] ?? '', $match) ? $match[1] : null, $files)));
    }

    /** Mods the owner added stay untouched, but must not be installed a second time. */
    private static function rejectDuplicates(Server $server, array $inventory, array $before, array $after): void
    {
        foreach ($inventory as $id => $file) {
            if (in_array((string) $id, self::projects($after), true)) {
                throw new DomainException("{$file['title']} ist bereits einzeln installiert und gehört auch zum Modpack. Entferne die Mod zuerst.");
            }
        }
        $added = array_diff(self::mods($after), self::mods($before));
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!$added || !collect($fs->getDirectory('/'))->contains('name', 'mods')) {
            return;
        }
        $own = array_diff(Paper::jars($fs->getDirectory('/mods')), self::mods($before), array_map(Plan::filename(...), $inventory));
        if ($jar = Paper::duplicate($own, $added)) {
            throw new DomainException("$jar liegt bereits als eigene Datei im Ordner mods. Entferne die Datei zuerst.");
        }
    }
}
