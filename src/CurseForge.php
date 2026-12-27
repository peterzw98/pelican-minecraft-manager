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

    private function get(string $path, array $params = [], ?array $body = null): array
    {
        if (!self::available()) {
            throw new Problem('curseforge_off');
        }
        $key = self::key();
        $data = Modrinth::fetch('curseforge', ($key !== '' ? 'https://api.curseforge.com/v1/' : 'https://api.curse.tools/v1/').$path,
            $params, $key !== '' ? ['x-api-key' => $key] : [], $body);
        if (!is_array($data['data'] ?? null)) {
            throw new RuntimeException('Invalid catalog');
        }

        return $data;
    }

    private static function number(string $id): int
    {
        if (!self::owns($id) || !Plan::validId($id)) {
            throw new Problem('reference');
        }

        return (int) substr($id, 3);
    }

    /**
     * @param  string|string[]  $loader  Several are possible for modpacks
     * @return array{items: array<string, array<string, mixed>>, total: int}
     */
    public function search(string $query, ?string $game, string|array $loader, string $type, int $page = 1, int $limit = 20): array
    {
        $wanted = array_values(array_intersect_key(self::LOADERS, array_flip((array) $loader)));
        // CurseForge refuses results beyond 10000.
        $index = min(10000 - $limit, (max(1, $page) - 1) * $limit);
        $data = $this->get('mods/search', array_filter([
            'gameId' => 432, 'classId' => self::CLASSES[$type], 'searchFilter' => $query, 'gameVersion' => $game,
            'modLoaderType' => count($wanted) === 1 ? $wanted[0] : null, 'modLoaderTypes' => count($wanted) > 1 ? json_encode($wanted) : null,
            'sortField' => 2, 'sortOrder' => 'desc', 'pageSize' => $limit, 'index' => $index,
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

    public function title(string $id): string
    {
        return (string) ($this->get('mods/'.self::number($id))['data']['name'] ?? $id);
    }

    public function resolve(string $id, ?string $pin, string $game, string $loader = 'paper'): array
    {
        if ($pin !== null) {
            throw new Problem('reference');
        }
        $project = $this->project($id, LoaderProfiles::plugins($loader) ? 'plugin' : 'mod');
        $files = $this->get('mods/'.self::number($id).'/files', array_filter([
            'gameVersion' => $game, 'modLoaderType' => self::LOADERS[$loader] ?? null, 'pageSize' => 50,
        ]))['data'];
        $release = Paper::release(array_map(fn ($file) => self::describe($file, $id, LoaderProfiles::plugins($loader) ? $loader : null), $files), $id, $game, $loader) ?? [];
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
            throw new Problem('project_type');
        }
        if (($project['allowModDistribution'] ?? null) === false) {
            throw $type === 'modpack' ? new Problem('pack_closed', ['name' => $project['name']]) : self::forbidden($project['name']);
        }

        return $project;
    }

    /** Releases of a modpack with their server pack, if there is one. Older files do not name their loader, which the manifest does later. */
    public function packs(string $id, array $kinds): array
    {
        $list = fn (array $filter) => array_map(fn ($file) => ['server' => ($file['serverPackFileId'] ?? 0) > 0 ? 'cf-'.$file['serverPackFileId'] : null] + self::describe($file, $id, $kinds),
            array_values($this->get('mods/'.self::number($id).'/files', $filter + ['pageSize' => 50])['data']));
        $files = $list([]);
        // The newest files may all be for other software.
        if (count($files) === 50 && !array_filter($files, fn ($file) => $file['version_type'] === 'release' && array_intersect($kinds, $file['loaders']))) {
            foreach ($kinds as $kind) {
                $files = [...$files, ...$list(['modLoaderType' => self::LOADERS[$kind]])];
            }
        }

        return $files;
    }

    /**
     * Mods of a client pack that belong on a server. Modrinth knows for many of them that they only work in the client,
     * and may offer the identical file if the author forbids downloads outside of CurseForge.
     *
     * @param  array  $list  "files" of the client pack
     * @return array{files: array<string, array>, projects: string[], skipped: int}
     */
    public function mods(array $list): array
    {
        $list = array_filter($list, fn ($file) => is_int($file['fileID'] ?? null) && is_int($file['projectID'] ?? null) && ($file['required'] ?? true) !== false);
        $files = $projects = [];
        foreach (array_chunk($list, 200) as $part) {
            $files += array_column($this->get('mods/files', body: ['fileIds' => array_column($part, 'fileID')])['data'], null, 'id');
            $projects += array_column($this->get('mods', body: ['modIds' => array_column($part, 'projectID')])['data'], null, 'id');
        }
        $mods = $known = $sides = [];
        foreach ($list as ['fileID' => $id, 'projectID' => $project]) {
            if (!isset($files[$id], $projects[$project])) {
                throw new Problem('pack_gone');
            }
            if ($projects[$project]['classId'] === self::CLASSES['mod']) {
                $mods[$project] = ['title' => $projects[$project]['name'], 'client' => self::clientOnly($files[$id]),
                    'allowed' => ($projects[$project]['allowModDistribution'] ?? null) !== false] + self::describe($files[$id], "cf-$project", null)['files'][0];
            }
        }
        foreach (array_chunk($mods, 200) as $part) {
            $known += app(Modrinth::class)->get('version_files', [], ['algorithm' => 'sha1', 'hashes' => array_column(array_column($part, 'hashes'), 'sha1')]);
        }
        foreach (array_chunk(array_unique(array_column($known, 'project_id')), 200) as $part) {
            $sides += array_column(app(Modrinth::class)->get('projects', ['ids' => json_encode($part)]), 'server_side', 'id');
        }
        $result = $forbidden = [];
        $skipped = 0;
        foreach ($mods as $project => $mod) {
            $hash = $mod['hashes']['sha1'];
            $twin = $known[$hash] ?? null;
            if ($mod['client'] || ($sides[$twin['project_id'] ?? ''] ?? null) === 'unsupported') {
                $skipped++;
                continue;
            }
            $url = $mod['allowed'] ? $mod['url'] : null;
            foreach ($url === null ? $twin['files'] ?? [] : [] as $file) {
                if (($file['hashes']['sha1'] ?? null) === $hash && preg_match('~\Ahttps://cdn\.modrinth\.com/data/[A-Za-z0-9]{8}/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\z~', $file['url'] ?? '')) {
                    $url = $file['url'];
                }
            }
            if ($url === null) {
                $forbidden[] = $mod['title'];
                continue;
            }
            $path = 'mods/'.$mod['filename'];
            if (!preg_match('~\Amods/[^/]+\.jar\z~i', $path) || !LoaderPack::wanted($path) || isset($result[$path])
                || (!str_starts_with($url, 'https://cdn.modrinth.com/') && !preg_match(self::address('jar'), $url))
                || !is_int($mod['size']) || $mod['size'] < 1 || $mod['size'] > Plan::MAX_FILE || !preg_match('/\A[a-f0-9]{40}\z/', $hash)) {
                throw new Problem('file_unusable', ['file' => $mod['filename']]);
            }
            $result[$path] = ['url' => $url, 'size' => $mod['size'], 'hash' => $hash];
        }
        if ($forbidden) {
            throw new Problem('pack_forbidden', ['names' => implode(', ', array_slice($forbidden, 0, 10)).(count($forbidden) > 10 ? ' …' : '')]);
        }

        return ['files' => $result, 'projects' => array_map(fn ($project) => "cf-$project", array_keys($mods)), 'skipped' => $skipped];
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
            throw new Problem('pack_closed', ['name' => $release['version_number']]);
        }
        if (!preg_match(self::address('zip'), $file['url']) || !is_int($file['size']) || $file['size'] < 100 || $file['size'] > Plan::MAX_TOTAL
            || !preg_match('/\A[a-f0-9]{40}\z/', $file['hashes']['sha1'])) {
            throw new Problem('pack_archive');
        }

        return ['url' => $file['url'], 'size' => $file['size'], 'hash' => $file['hashes']['sha1']];
    }

    public static function address(string $extension): string
    {
        return '~\Ahttps://(?:edge|mediafilez)\.forgecdn\.net/files/\d+/\d+/[^/?#\\\\\s]+\.'.$extension.'\z~iD';
    }

    private static function forbidden(string $title): DomainException
    {
        return new Problem('forbidden', ['name' => $title]);
    }

    private static function clientOnly(array $file): bool
    {
        $tags = (array) ($file['gameVersions'] ?? []);

        return in_array('Client', $tags, true) && !in_array('Server', $tags, true);
    }

    /** @param string|string[]|null $loader Used if the file does not name a loader */
    private static function describe(array $file, string $project, string|array|null $loader): array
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
            'game_versions' => array_values($tags), 'loaders' => $loaders ?: (array) $loader, 'dependencies' => array_values($dependencies),
            'files' => [['primary' => true, 'filename' => $name, 'url' => $url, 'size' => $file['fileLength'] ?? null,
                'hashes' => ['sha1' => strtolower((string) (array_column((array) ($file['hashes'] ?? []), 'value', 'algo')[1] ?? ''))]]],
        ];
    }
}
