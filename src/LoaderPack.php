<?php

namespace MinecraftManager;

use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use DomainException;
use RuntimeException;
use ZipArchive;

final class LoaderPack
{
    private static function path(string $path): bool
    {
        if (strlen($path) > 200 || preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
            return false;
        }
        return preg_match('~\Amods/[A-Za-z0-9._+ ()%-]+\.jar\z~', $path)
            || preg_match('~\A(?:config|defaultconfigs)/(?:[A-Za-z0-9_+-][A-Za-z0-9_. +()-]*/){0,5}[A-Za-z0-9_+-][A-Za-z0-9_. +()-]*\.(?:toml|json|json5|yaml|yml|cfg|conf|properties|txt|snbt|xml)\z~i', $path);
    }

    public static function manifest(array $index, string $kind, string $version): array
    {
        $dependency = $kind === 'fabric' ? 'fabric-loader' : 'forge';
        $expected = ['minecraft'=>LoaderProfiles::MINECRAFT, $dependency=>$version];
        $found = $index['dependencies'] ?? [];
        if (($index['game'] ?? null) !== 'minecraft' || ($index['formatVersion'] ?? null) !== 1
            || !is_array($found) || count($expected) !== count($found) || array_diff_assoc($expected, $found)
            || !is_array($index['files'] ?? null) || count($index['files']) > 200) {
            throw new DomainException("Das Pack benötigt andere Minecraft- oder Loader-Versionen. Erwartet: $kind $version für ".LoaderProfiles::MINECRAFT.'.');
        }

        $files = [];
        foreach ($index['files'] as $entry) {
            if (($entry['env']['server'] ?? 'required') !== 'required') {
                continue;
            }
            $path = $entry['path'] ?? '';
            $url = $entry['downloads'][0] ?? '';
            $size = $entry['fileSize'] ?? null;
            $hash = $entry['hashes']['sha512'] ?? '';
            if (!is_string($path) || !self::path($path) || !str_starts_with($path, 'mods/')
                || !is_string($url) || !preg_match('~\Ahttps://cdn\.modrinth\.com/data/[A-Za-z0-9]{8}/versions/[A-Za-z0-9]{8}/[A-Za-z0-9_.+%() -]+\.jar\z~', $url)
                || !is_int($size) || $size < 1 || $size > 33554432
                || !is_string($hash) || !preg_match('/\A[a-f0-9]{128}\z/', $hash) || isset($files[$path])) {
                throw new DomainException('Pack enthält einen nicht unterstützten Download oder Dateipfad.');
            }
            $files[$path] = compact('url', 'hash', 'size');
        }

        return $files;
    }

    private static function read(string $body, string $kind, string $version): array
    {
        $temp = tempnam(sys_get_temp_dir(), 'mm-loader-pack-');
        if ($temp === false) {
            throw new RuntimeException('Cannot create temporary file');
        }
        $zip = new ZipArchive;
        try {
            file_put_contents($temp, $body);
            if ($zip->open($temp, ZipArchive::RDONLY) !== true) {
                throw new DomainException('Das Pack-Archiv ist ungültig.');
            }
            try {
                $stat = $zip->statName('modrinth.index.json');
                if (!$stat || $stat['size'] > 262144 || $zip->numFiles > 512) {
                    throw new DomainException('Manifest oder Archiv zu groß.');
                }
                $files = self::manifest(json_decode($zip->getFromName('modrinth.index.json', 262145), true, flags: JSON_THROW_ON_ERROR), $kind, $version);
                $layers = [[], []];
                $configBytes = 0;
                for ($i=0; $i<$zip->numFiles; $i++) {
                    $name = $zip->getNameIndex($i);
                    if ($name === 'modrinth.index.json' || str_ends_with($name, '/') || str_starts_with($name, 'client-overrides/')) {
                        continue;
                    }
                    $layer = str_starts_with($name, 'server-overrides/') ? 1 : 0;
                    $prefix = $layer ? 'server-overrides/' : 'overrides/';
                    $path = substr($name, strlen($prefix));
                    $size = $zip->statIndex($i)['size'];
                    if (!str_starts_with($name, $prefix) || !self::path($path) || str_starts_with($path, 'mods/')
                        || $size > 131072 || ($configBytes += $size) > 1048576 || isset($layers[$layer][$path])) {
                        throw new DomainException('Dieses Pack enthält zusätzliche Skripte oder nicht unterstützte Override-Dateien.');
                    }
                    $data = $zip->getFromIndex($i, 131073);
                    if (!is_string($data) || strlen($data) !== $size || str_contains($data, "\0")) {
                        throw new DomainException('Ungültige Konfigurationsdatei.');
                    }
                    $layers[$layer][$path] = ['size'=>$size, 'hash'=>hash('sha512', $data), 'data'=>base64_encode($data)];
                }
                $files += $layers[1] + $layers[0];
                if (!$files || array_sum(array_column($files, 'size')) > 134217728
                    || count(array_unique(array_map('strtolower', array_keys($files)))) !== count($files)) {
                    throw new DomainException('Das Pack ist leer, überschreitet 128 MiB oder enthält kollidierende Dateinamen.');
                }

                return $files;
            } finally {
                $zip->close();
            }
        } finally {
            unlink($temp);
        }
    }

    public static function preview(Server $server, User $user, string $reference, bool $remove = false): array
    {
        $plan = Operations::basePlan($server, $user, 'loader-pack');
        $kind = LoaderProfiles::kind($server);
        $version = LoaderProfiles::version($server);
        if (!in_array($kind, ['fabric', 'forge'], true) || !$version) {
            throw new DomainException('Wähle zuerst ein Fabric- oder Forge-Profil.');
        }
        $loaderBefore = Operations::loaderPack($server->uuid);
        $loaderAfter = null;
        if ($remove) {
            if (!$loaderBefore) {
                throw new DomainException('Kein Pack installiert.');
            }
        } else {
            if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{1,63}\z/', $reference)) {
                throw new DomainException('Bitte Projektnamen aus der Modrinth-Adresse eingeben.');
            }
            $catalog = app(Modrinth::class);
            $project = $catalog->get("project/$reference", []);
            $id = $project['id'] ?? '';
            if (!Plan::validId($id) || ($project['project_type'] ?? null) !== 'modpack' || ($loaderBefore && $loaderBefore['id'] !== $id)) {
                throw new DomainException('Diese Aktion benötigt das aktuell installierte Modrinth-Projekt.');
            }
            foreach ($catalog->get("project/$id/version", ['loaders'=>json_encode([$kind]), 'game_versions'=>json_encode([$plan['game']])]) as $release) {
                $pin = $release['id'] ?? '';
                if (!Plan::validId($pin) || ($release['project_id'] ?? null) !== $id || ($release['version_type'] ?? null) !== 'release'
                    || !in_array($kind, $release['loaders'] ?? [], true) || !in_array($plan['game'], $release['game_versions'] ?? [], true)) {
                    continue;
                }
                if (($loaderBefore['version'] ?? null) === $pin) {
                    throw new DomainException('Dieses Pack ist aktuell.');
                }
                $files = array_values(array_filter($release['files'] ?? [], fn ($file) => ($file['primary'] ?? false) === true));
                $archive = $files[0] ?? [];
                $hash = $archive['hashes']['sha512'] ?? '';
                if (count($files) !== 1 || !preg_match("~\Ahttps://cdn\.modrinth\.com/data/$id/versions/$pin/[A-Za-z0-9_.+%() -]+\.mrpack\z~", $archive['url'] ?? '')
                    || !is_int($archive['size'] ?? null) || $archive['size'] < 1 || $archive['size'] > 8388608
                    || !preg_match('/\A[a-f0-9]{128}\z/', $hash)) {
                    throw new DomainException('Pack-Archiv oder SHA-512 fehlt oder ist nicht freigegeben.');
                }
                $body = ApplyPlan::download(['url'=>$archive['url'], 'size'=>$archive['size'], 'hash'=>$hash]);
                $loaderAfter = ['id'=>$id, 'version'=>$pin, 'title'=>$project['title'], 'number'=>$release['version_number'],
                    'files'=>self::read($body, $kind, $version)];
                break;
            }
            if (!$loaderAfter) {
                throw new DomainException('Keine stabile Pack-Version für dieses Profil gefunden.');
            }
        }
        self::rejectDuplicates($server, $loaderBefore['files'] ?? [], $loaderAfter['files'] ?? []);
        $before = $after = Operations::inventory($server->uuid);

        return $plan + compact('before', 'after', 'loaderBefore', 'loaderAfter');
    }

    /** Pack whose mods are really in the folder. A partly missing pack stays unchanged and needs a manual check. */
    public static function present(array $names, ?array $current, array $known): ?array
    {
        $mods = fn (array $pack) => array_map('basename', array_filter(array_keys($pack['files']), fn ($path) => str_starts_with($path, 'mods/')));
        foreach (array_filter([$current, ...$known]) as $pack) {
            if ($mods($pack) && !array_diff($mods($pack), $names)) {
                return $pack;
            }
        }

        return $current && array_intersect($mods($current), $names) ? $current : null;
    }

    /** @return string[] Modrinth project IDs of the downloaded pack files. */
    public static function projects(array $files): array
    {
        return array_values(array_filter(array_map(
            fn ($file) => preg_match('~/data/([A-Za-z0-9]{8})/~', $file['url'] ?? '', $match) ? $match[1] : null, $files)));
    }

    /** Mods the owner added stay untouched, but must not be installed a second time. */
    private static function rejectDuplicates(Server $server, array $before, array $after): void
    {
        $mods = fn (array $files) => array_map('basename', array_filter(array_keys($files), fn ($path) => str_starts_with($path, 'mods/')));
        $added = array_diff($mods($after), $mods($before));
        foreach (Operations::inventory($server->uuid) as $id => $file) {
            if (in_array((string) $id, self::projects($after), true)) {
                throw new DomainException("{$file['title']} ist bereits einzeln installiert und gehört auch zum Modpack. Entferne die Mod zuerst.");
            }
        }
        $items = $added ? self::directory(app(DaemonFileRepository::class)->setServer($server), 'mods') : null;
        if ($items && ($jar = Paper::duplicate(array_diff(Paper::jars($items), $mods($before)), $added))) {
            throw new DomainException("$jar liegt bereits als eigene Datei im Ordner mods. Entferne die Datei zuerst.");
        }
    }

    private static function directory(DaemonFileRepository $fs, string $parent, bool $create = false): ?array
    {
        $directory = '/';
        foreach (explode('/', $parent) as $component) {
            $entry = collect($fs->getDirectory($directory))->firstWhere('name', $component);
            if ($entry === null) {
                if (!$create) {
                    return null;
                }
                $fs->createDirectory($component, $directory)->throw();
                $entry = collect($fs->getDirectory($directory))->firstWhere('name', $component);
            }
            if (!($entry['directory'] ?? false) || ($entry['symlink'] ?? true)) {
                throw new RuntimeException('Unsafe parent directory');
            }
            $directory = rtrim($directory, '/').'/'.$component;
        }

        return $fs->getDirectory($directory);
    }

    private static function assertFile(DaemonFileRepository $fs, string $path, ?array $expected): void
    {
        if (!self::path($path)) {
            throw new RuntimeException('Unexpected file path');
        }
        $items = self::directory($fs, dirname($path));
        $item = collect($items)->firstWhere('name', basename($path));
        if ($expected === null && $item === null) {
            return;
        }
        if ($expected === null || !($item['file'] ?? false) || ($item['symlink'] ?? true)
            || $item['size'] !== $expected['size']
            || hash('sha512', $fs->getContent('/'.$path, max(1, $expected['size']))) !== $expected['hash']) {
            throw new RuntimeException('Installed file differs from plan');
        }
    }

    public static function apply(Server $server, array $plan, callable $guard, callable $writing): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $before = $plan['loaderBefore']['files'] ?? [];
        $after = $plan['loaderAfter']['files'] ?? [];
        $paths = array_keys($before + $after);
        foreach ($paths as $path) {
            self::assertFile($fs, $path, $before[$path] ?? null);
        }

        $changed = array_filter($after, fn ($file, $path) => ($before[$path]['hash'] ?? null) !== $file['hash'], ARRAY_FILTER_USE_BOTH);
        $payloads = array_map(fn ($file) => isset($file['data']) ? base64_decode($file['data'], true) : ApplyPlan::download($file), $changed);
        $guard();
        foreach ($paths as $path) {
            self::assertFile($fs, $path, $before[$path] ?? null);
        }
        $writing();
        foreach ($payloads as $path => $data) {
            self::directory($fs, dirname($path), true);
            self::assertFile($fs, $path, $before[$path] ?? null);
            $fs->putContent('/'.$path, $data)->throw();
            self::assertFile($fs, $path, $after[$path]);
        }
        foreach (array_diff_key($before, $after) as $path => $file) {
            $guard();
            self::assertFile($fs, $path, $file);
            $fs->deleteFiles('/'.dirname($path), [basename($path)])->throw();
            self::assertFile($fs, $path, null);
        }
        foreach ($paths as $path) {
            self::assertFile($fs, $path, $after[$path] ?? null);
        }
    }
}
