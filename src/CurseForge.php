<?php

namespace MinecraftManager;

use DomainException;
use RuntimeException;

/**
 * CurseForge with an own API key, or without one through a public mirror if the operator allows it.
 * Projects and files are called "cf-123" to keep them apart from Modrinth, and files are described like Modrinth releases.
 */
final class CurseForge
{
    private const LOADERS = ['forge' => 1, 'fabric' => 4, 'quilt' => 5, 'neoforge' => 6];

    private const CLASSES = ['plugin' => 5, 'mod' => 6, 'modpack' => 4471];

    public static function key(): string
    {
        return trim((string) config('minecraft-manager.curseforge.key'));
    }

    public static function available(): bool
    {
        return self::key() !== '' || config('minecraft-manager.curseforge.mirror') === true;
    }

    public static function owns(string|int $id): bool
    {
        return str_starts_with((string) $id, 'cf-');
    }

    private function get(string $path, array $params = []): array
    {
        if (!self::available()) {
            throw new DomainException('CurseForge ist auf diesem Panel nicht eingerichtet.');
        }
        $key = self::key();
        $data = Modrinth::fetch('curseforge', ($key !== '' ? 'https://api.curseforge.com/v1/' : 'https://api.curse.tools/v1/').$path,
            $params, $key !== '' ? ['x-api-key' => $key] : []);
        if (!is_array($data['data'] ?? null)) {
            throw new RuntimeException('Invalid catalog');
        }

        return $data;
    }

    private static function number(string $id): int
    {
        if (!self::owns($id) || !Plan::validId($id)) {
            throw new DomainException('Ungültige Referenz.');
        }

        return (int) substr($id, 3);
    }

    /** @return array{items: array<string, array<string, mixed>>, total: int} */
    public function search(string $query, ?string $game, string $loader, string $type, int $page = 1, int $limit = 20): array
    {
        // CurseForge refuses results beyond 10000.
        $index = min(10000 - $limit, (max(1, $page) - 1) * $limit);
        $data = $this->get('mods/search', array_filter([
            'gameId' => 432, 'classId' => self::CLASSES[$type], 'searchFilter' => $query, 'gameVersion' => $game,
            'modLoaderType' => self::LOADERS[$loader] ?? null, 'sortField' => 2, 'sortOrder' => 'desc', 'pageSize' => $limit, 'index' => $index,
        ], fn ($value) => $value !== null && $value !== ''));
        $items = [];
        foreach ($data['data'] as $mod) {
            $files = (array) ($mod['latestFiles'] ?? []);
            if (!is_int($mod['id'] ?? null) || !is_string($mod['name'] ?? null)
                || ($files && !array_filter($files, fn ($file) => !self::clientOnly($file)))) {
                continue;
            }
            $text = fn (mixed $value) => is_string($value) ? $value : null;
            $icon = $text($mod['logo']['thumbnailUrl'] ?? null);
            $url = $text($mod['links']['websiteUrl'] ?? null);
            $items['cf-'.$mod['id']] = [
                'id' => 'cf-'.$mod['id'], 'title' => $mod['name'], 'description' => $text($mod['summary'] ?? null) ?? '',
                'icon' => $icon && str_starts_with($icon, 'https://media.forgecdn.net/') ? $icon : null,
                'url' => $url && str_starts_with($url, 'https://www.curseforge.com/') ? $url : null,
                'author' => $text($mod['authors'][0]['name'] ?? null), 'downloads' => (int) ($mod['downloadCount'] ?? 0),
                'modified' => $text($mod['dateReleased'] ?? null),
            ];
        }

        return ['items' => $items, 'total' => min(10000, (int) ($data['pagination']['totalCount'] ?? count($items)))];
    }

    public function resolve(string $id, ?string $pin, string $game, string $loader = 'paper'): array
    {
        if ($pin !== null) {
            throw new DomainException('Ungültige Referenz.');
        }
        $project = $this->project($id, $loader === 'paper' ? 'plugin' : 'mod');
        $files = $this->get('mods/'.self::number($id).'/files', array_filter([
            'gameVersion' => $game, 'modLoaderType' => self::LOADERS[$loader] ?? null, 'pageSize' => 50,
        ]))['data'];
        $release = Paper::release(array_map(fn ($file) => self::describe($file, $id, $loader === 'paper' ? 'paper' : null), $files), $id, $game, $loader) ?? [];
        if ($release && $release['files'][0]['url'] === null) {
            throw self::forbidden($project['name']);
        }
        $file = Plan::artifact($release, $game, $loader);
        $file['title'] = $project['name'];

        return $file;
    }

    public function project(string $id, string $type): array
    {
        $project = $this->get('mods/'.self::number($id))['data'];
        if (($project['id'] ?? null) !== self::number($id) || ($project['gameId'] ?? null) !== 432
            || ($project['classId'] ?? null) !== self::CLASSES[$type] || !is_string($project['name'] ?? null)) {
            throw new DomainException('Dieses Projekt passt nicht zu diesem Server.');
        }
        if (($project['allowModDistribution'] ?? null) === false) {
            throw self::forbidden($project['name']);
        }

        return $project;
    }

    /** Releases of a modpack that come with a server pack. Older files do not name their loader, which the manifest does later. */
    public function packs(string $id, string $kind): array
    {
        $files = $this->get('mods/'.self::number($id).'/files', ['pageSize' => 50])['data'];
        $files = array_filter($files, fn ($file) => is_int($file['serverPackFileId'] ?? null) && $file['serverPackFileId'] > 0);
        if (!$files) {
            throw new DomainException('Der Autor bietet für dieses Modpack kein Serverpaket an.');
        }

        return array_map(fn ($file) => ['server' => 'cf-'.$file['serverPackFileId']] + self::describe($file, $id, $kind), array_values($files));
    }

    public function file(string $id, string $file): array
    {
        return self::describe($this->get('mods/'.self::number($id).'/files/'.self::number($file))['data'], $id, null);
    }

    /** @return array{url: string, size: int, hash: string} */
    public static function archive(array $release): array
    {
        $file = $release['files'][0];
        if ($file['url'] === null) {
            throw self::forbidden($release['version_number']);
        }
        if (!preg_match(self::address('zip'), $file['url']) || !is_int($file['size']) || $file['size'] < 100 || $file['size'] > Plan::MAX_TOTAL
            || !preg_match('/\A[a-f0-9]{40}\z/', $file['hashes']['sha1'])) {
            throw new DomainException('Das Pack-Archiv ist zu groß oder hat keine gültige Prüfsumme.');
        }

        return ['url' => $file['url'], 'size' => $file['size'], 'hash' => $file['hashes']['sha1']];
    }

    public static function address(string $extension): string
    {
        return '~\Ahttps://(?:edge|mediafilez)\.forgecdn\.net/files/\d+/\d+/[^/?#\\\\\s]+\.'.$extension.'\z~iD';
    }

    private static function forbidden(string $title): DomainException
    {
        return new DomainException("$title: Der Autor erlaubt den Download nur direkt bei CurseForge. Lade die Datei dort herunter und kopiere sie selbst auf den Server.");
    }

    private static function clientOnly(array $file): bool
    {
        $tags = (array) ($file['gameVersions'] ?? []);

        return in_array('Client', $tags, true) && !in_array('Server', $tags, true);
    }

    /** @param ?string $loader Used if the file does not name a loader */
    private static function describe(array $file, string $project, ?string $loader): array
    {
        $tags = array_filter((array) ($file['gameVersions'] ?? []), is_string(...));
        $loaders = array_values(array_intersect(array_map(strtolower(...), $tags), array_keys(self::LOADERS)));
        $dependencies = [];
        foreach ((array) ($file['dependencies'] ?? []) as $dependency) {
            $type = [3 => 'required', 5 => 'incompatible'][$dependency['relationType'] ?? 0] ?? 'optional';
            $dependencies[$type.($dependency['modId'] ?? '')] = ['dependency_type' => $type, 'project_id' => 'cf-'.($dependency['modId'] ?? '')];
        }
        $url = is_string($file['downloadUrl'] ?? null) && $file['downloadUrl'] !== '' ? str_replace(' ', '%20', $file['downloadUrl']) : null;
        $name = (string) ($file['fileName'] ?? '');

        return [
            'id' => 'cf-'.($file['id'] ?? ''), 'project_id' => ($file['modId'] ?? null) === self::number($project) ? $project : null,
            'version_type' => ($file['releaseType'] ?? null) === 1 && ($file['isAvailable'] ?? null) === true && !self::clientOnly($file) ? 'release' : 'other',
            'version_number' => preg_replace('/\.(?:jar|zip)\z/i', '', (string) ($file['displayName'] ?? $name)),
            'game_versions' => array_values($tags), 'loaders' => $loaders ?: array_filter([$loader]), 'dependencies' => array_values($dependencies),
            'files' => [['primary' => true, 'filename' => $name, 'url' => $url, 'size' => $file['fileLength'] ?? null,
                'hashes' => ['sha1' => strtolower((string) (array_column((array) ($file['hashes'] ?? []), 'value', 'algo')[1] ?? ''))]]],
        ];
    }
}
