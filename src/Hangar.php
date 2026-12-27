<?php

namespace MinecraftManager;

use RuntimeException;

/** Plugins from the catalog of the Paper team. Projects and versions are called "hg-123" and described like Modrinth releases. */
final class Hangar
{
    private const ADDRESS = '~\Ahttps://hangarcdn\.papermc\.io/plugins/[^/?#\\\\\s]+/[^/?#\\\\\s]+/versions/[^/?#\\\\\s]+/PAPER/[^/?#\\\\\s]+\.jar\z~iD';

    public static function owns(string|int $id): bool
    {
        return str_starts_with((string) $id, 'hg-');
    }

    public static function address(): string
    {
        return self::ADDRESS;
    }

    private static function get(string $path, array $params = []): array
    {
        return Modrinth::fetch('hangar', 'https://hangar.papermc.io/api/v1/'.$path, $params);
    }

    /** @return array{items: array<string, array<string, mixed>>, total: int} */
    public function search(string $query, ?string $game, string $loader, string $type, int $page = 1, int $limit = 20): array
    {
        $data = self::get('projects', array_filter(['query' => $query, 'platform' => 'PAPER', 'version' => $game,
            'limit' => $limit, 'offset' => (max(1, $page) - 1) * $limit, 'sort' => '-downloads'], fn ($value) => $value !== null && $value !== ''));
        if (!is_array($data['result'] ?? null)) {
            throw new RuntimeException('Invalid catalog');
        }
        $items = [];
        foreach ($data['result'] as $project) {
            if (!is_int($project['id'] ?? null) || !is_string($project['name'] ?? null) || ($project['visibility'] ?? null) !== 'public') {
                continue;
            }
            $text = fn (mixed $value) => is_string($value) ? $value : null;
            $icon = $text($project['avatarUrl'] ?? null);
            $path = ($project['namespace']['owner'] ?? '').'/'.($project['namespace']['slug'] ?? '');
            $items['hg-'.$project['id']] = [
                'id' => 'hg-'.$project['id'], 'title' => $project['name'], 'description' => $text($project['description'] ?? null) ?? '',
                'icon' => $icon && str_starts_with($icon, 'https://hangarcdn.papermc.io/') ? $icon : null,
                'url' => preg_match('~\A[\w.-]+/[\w.-]+\z~', $path) ? "https://hangar.papermc.io/$path" : null,
                'author' => $text($project['namespace']['owner'] ?? null), 'downloads' => (int) ($project['stats']['downloads'] ?? 0),
                'modified' => $text($project['lastUpdated'] ?? null),
            ];
        }

        return ['items' => $items, 'total' => (int) ($data['pagination']['count'] ?? count($items))];
    }

    public function title(string $id): string
    {
        return (string) (self::get('projects/'.(int) substr($id, 3))['name'] ?? $id);
    }

    public function resolve(string $id, ?string $pin, string $game, string $loader = 'paper'): array
    {
        if (!self::owns($id) || !Plan::validId($id) || $pin !== null) {
            throw new Problem('reference');
        }
        $number = (int) substr($id, 3);
        $project = self::get("projects/$number");
        $slug = $project['namespace']['slug'] ?? null;
        if ($loader !== 'paper' || ($project['id'] ?? null) !== $number || ($project['visibility'] ?? null) !== 'public'
            || !is_string($project['name'] ?? null) || !is_string($slug) || !preg_match('/\A[\w.-]+\z/', $slug)) {
            throw new Problem('project_type');
        }
        $versions = self::get("projects/$slug/versions", ['limit' => 10, 'platform' => 'PAPER', 'platformVersion' => $game, 'channel' => 'Release'])['result'] ?? [];
        $release = Paper::release(array_map(fn ($version) => self::describe($version), $versions), $id, $game) ?? [];
        if ($release && $release['files'][0]['url'] === null) {
            throw new Problem('hangar_external', ['name' => $project['name']]);
        }

        return ['title' => $project['name']] + Plan::artifact($release, $game);
    }

    private static function describe(array $version): array
    {
        $file = $version['downloads']['PAPER'] ?? [];
        $url = is_string($file['downloadUrl'] ?? null) ? str_replace(' ', '%20', $file['downloadUrl']) : null;

        return [
            'id' => 'hg-'.($version['id'] ?? ''), 'project_id' => 'hg-'.($version['projectId'] ?? ''), 'version_number' => $version['name'] ?? null,
            'version_type' => ($version['channel']['name'] ?? null) === 'Release' && ($version['visibility'] ?? null) === 'public' ? 'release' : 'other',
            'game_versions' => $version['platformDependencies']['PAPER'] ?? [], 'loaders' => ['paper'],
            'dependencies' => array_map(fn ($dependency) => ['dependency_type' => ($dependency['required'] ?? true) ? 'required' : 'optional',
                'project_id' => isset($dependency['projectId']) ? 'hg-'.$dependency['projectId'] : null], $version['pluginDependencies']['PAPER'] ?? []),
            // Files outside of Hangar have no name, size or checksum.
            'files' => [['primary' => true, 'filename' => $file['fileInfo']['name'] ?? 'external.jar', 'url' => $url,
                'size' => $file['fileInfo']['sizeBytes'] ?? null, 'hashes' => ['sha256' => strtolower((string) ($file['fileInfo']['sha256Hash'] ?? ''))]]],
        ];
    }
}
