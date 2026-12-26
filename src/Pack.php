<?php

namespace MinecraftManager;

use DomainException;
use ZipArchive;

final class Pack
{
    public static function index(array $manifest, string $game): array
    {
        $dependencies = $manifest['dependencies'] ?? null;
        if (($manifest['formatVersion'] ?? null) !== 1 || ($manifest['game'] ?? null) !== 'minecraft'
            || $dependencies !== ['minecraft'=>$game] || !is_array($files = $manifest['files'] ?? null)
            || !array_is_list($files) || count($files) > 8) {
            throw new DomainException('Dieses Pack benötigt einen anderen Loader, eine andere Spielversion oder zu viele Dateien.');
        }

        $entries = [];
        foreach ($files as $file) {
            if (($file['env']['server'] ?? 'required') === 'unsupported') {
                continue;
            }

            $url = $file['downloads'][0] ?? '';
            $path = $file['path'] ?? '';
            if (($file['env']['server'] ?? 'required') !== 'required'
                || !is_string($path) || !preg_match('~\Aplugins/[A-Za-z0-9._+ -]+\.jar\z~', $path)
                || !is_string($url)
                || !preg_match('~\Ahttps://cdn\.modrinth\.com/data/([a-zA-Z0-9]{8})/versions/([a-zA-Z0-9]{8})/[^/]+\.jar\z~', $url, $parts)
                || isset($entries[$parts[1]])) {
                throw new DomainException('Der Schreibtest unterstützt ausschließlich eindeutige Paper-Plugins aus Modrinth.');
            }
            $entries[$parts[1]] = ['pin'=>$parts[2], 'url'=>$url, 'hash'=>$file['hashes']['sha512'] ?? null,
                'size'=>$file['fileSize'] ?? null];
        }

        return $entries;
    }

    private static function read(string $body): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mm-pack-');
        if ($path === false) {
            throw new DomainException('Temporäre Datei konnte nicht angelegt werden.');
        }
        try {
            file_put_contents($path, $body);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new DomainException('Ungültiges Pack-Archiv.');
            }
            try {
                if ($zip->numFiles !== 1 || $zip->getNameIndex(0) !== 'modrinth.index.json'
                    || $zip->statIndex(0)['size'] > 131072) {
                    throw new DomainException('Dieses Pack enthält zusätzliche Dateien oder Overrides.');
                }

                return json_decode($zip->getFromIndex(0, 131073), true, flags: JSON_THROW_ON_ERROR);
            } finally {
                $zip->close();
            }
        } finally {
            unlink($path);
        }
    }

    public static function resolve(Modrinth $catalog, string $id, string $game): array
    {
        if (!Plan::validId($id)) {
            throw new DomainException('Unbekanntes Pack.');
        }
        $project = $catalog->get("project/$id", []);
        if (($project['project_type'] ?? null) !== 'modpack' || ($project['id'] ?? null) !== $id) {
            throw new DomainException('Kein Modrinth-Modpack.');
        }
        foreach ($catalog->get("project/$id/version", ['game_versions'=>json_encode([$game])]) as $version) {
            $versionId = $version['id'] ?? null;
            if (($version['project_id'] ?? null) !== $id || !Plan::validId($versionId)
                || ($version['version_type'] ?? null) !== 'release'
                || !in_array($game, $version['game_versions'] ?? [], true)) {
                continue;
            }
            $files = array_values(array_filter($version['files'], fn ($file) => ($file['primary'] ?? false) === true));
            $file = $files[0] ?? [];
            if (count($files) !== 1 || !preg_match("~\Ahttps://cdn\.modrinth\.com/data/$id/versions/$versionId/[A-Za-z0-9_.+%-]+\.mrpack\z~", $file['url'] ?? '')
                || !is_int($file['size'] ?? null) || $file['size'] < 1 || $file['size'] > 1048576
                || !preg_match('/\A[a-f0-9]{128}\z/', $file['hashes']['sha512'] ?? '')) {
                throw new DomainException('Pack-Datei oder SHA-512-Prüfsumme nicht freigegeben.');
            }
            $entries = self::index(self::read(ApplyPlan::download([
                'url'=>$file['url'], 'size'=>$file['size'], 'hash'=>$file['hashes']['sha512'],
            ])), $game);
            $resolved = [];
            foreach ($entries as $key => $entry) {
                $plugin = $catalog->resolve((string) $key, $entry['pin'], $game);
                if ($plugin['hash'] !== $entry['hash'] || $plugin['size'] !== $entry['size'] || $plugin['url'] !== $entry['url']) {
                    throw new DomainException('Pack-Manifest und Plugin-Release stimmen nicht überein.');
                }
                $resolved[$key] = $plugin;
            }
            if (!$resolved) {
                throw new DomainException('Dieses Pack enthält keine verwaltbaren Server-Plugins.');
            }

            return [
                'id'=>$id, 'version'=>$versionId, 'number'=>(string) $version['version_number'],
                'title'=>(string) $project['title'], 'members'=>array_keys($resolved), 'files'=>$resolved,
            ];
        }
        throw new DomainException('Keine stabile Pack-Version für diese Spielversion verfügbar.');
    }

    public static function merge(array $before, ?array $old, array $new): array
    {
        if ($old && ($old['id'] !== $new['id'] || $old['version'] === $new['version'])) {
            throw new DomainException('Das gewählte Pack ist bereits aktuell oder gehört zu einer anderen Installation.');
        }
        foreach ($old['members'] ?? [] as $member) {
            unset($before[$member]);
        }
        if (array_intersect_key($before, $new['files'])) {
            throw new DomainException('Das Pack überschneidet sich mit einzeln verwalteten Plugins.');
        }
        $after = $before + $new['files'];
        Plan::validate($after);

        return $after;
    }
}
