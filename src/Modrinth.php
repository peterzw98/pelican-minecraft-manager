<?php

namespace MinecraftManager;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

final class Modrinth
{
    public const AGENT = 'Pelican-MinecraftManager/1.0.11';

    public function get(string $path, array $params, ?array $body = null): array
    {
        return self::fetch('modrinth', 'https://api.modrinth.com/v2/'.$path, $params, body: $body);
    }

    /** Request to a catalog with a short cache and limits per provider. Headers may hold a key, so they never reach the cache. */
    public static function fetch(string $provider, string $url, array $params, array $headers = [], ?array $body = null): array
    {
        $key = 'mm:v3:'.hash('sha256', serialize([$url, $params, $body]));

        return Cache::remember($key, 300, function () use ($provider, $url, $params, $headers, $body) {
            if (Cache::has("mm:cooldown:$provider")) {
                throw new RuntimeException('Request limit');
            }
            if (!RateLimiter::attempt("mm:provider:$provider:".auth()->id(), 120, fn () => true)
                || !RateLimiter::attempt("mm:provider:$provider", 240, fn () => true)) {
                throw new Problem('throttled');
            }

            $request = Http::withUserAgent(self::AGENT)->withHeaders($headers)
                ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout($body === null ? 8 : 20);
            $response = $body === null ? $request->get($url, $params) : $request->post($url, $body);

            if ($response->status() === 429) {
                $retry = $response->header('Retry-After');
                $seconds = is_numeric($retry) ? (int) $retry : (int) strtotime((string) $retry) - time();
                Cache::put("mm:cooldown:$provider", true, max(60, $seconds, (int) $response->header('X-Ratelimit-Reset')));
            }
            if (!$response->ok() || !is_array($data = $response->json())) {
                throw new RuntimeException('Catalog unavailable');
            }

            return $data;
        });
    }

    /** Modrinth does not know of many server plugins whether they support servers. For mods that is a reason to refuse them. */
    private static function sides(string $loader): array
    {
        return LoaderProfiles::plugins($loader) ? ['required', 'optional', 'unknown'] : ['required', 'optional'];
    }

    public function title(string $id): string
    {
        return (string) ($this->get("project/$id", [])['title'] ?? $id);
    }

    public function resolve(string $id, ?string $pin, string $game, string $loader = 'paper'): array
    {
        if (!Plan::validId($id) || ($pin !== null && !Plan::validId($pin))) {
            throw new Problem('reference');
        }
        $project = $this->get("project/$id", []);
        if (($project['id'] ?? null) !== $id || !in_array($project['server_side'] ?? null, self::sides($loader), true)) {
            throw new Problem('server_side');
        }
        $versions = $pin ? [$this->get("version/$pin", [])] : $this->get("project/$id/version", [
            'loaders' => json_encode(LoaderProfiles::labels($loader)), 'game_versions' => json_encode([$game]),
        ]);
        $file = Plan::artifact(Paper::release($versions, $id, $game, $loader) ?? [], $game, $loader);
        $file['title'] = (string) $project['title'];

        return $file;
    }

    /**
     * @param  string|string[]  $loader  Several are possible for modpacks
     * @return array{items: array<string, array<string, mixed>>, total: int}
     */
    public function search(string $query, ?string $game, string|array $loader, string $type, int $page = 1, int $limit = 20): array
    {
        $labels = array_merge(...array_map(LoaderProfiles::labels(...), (array) $loader));
        $loader = ((array) $loader)[0];
        $data = $this->get('search', [
            'query' => $query,
            'facets' => json_encode([['project_type:'.$type], array_map(fn ($label) => "categories:$label", $labels), ...($game ? [['versions:'.$game]] : []), array_map(fn ($side) => "server_side:$side", self::sides($loader))]),
            'limit' => $limit,
            'offset' => (max(1, $page) - 1) * $limit,
        ]);
        if (!is_array($data['hits'] ?? null)) {
            throw new RuntimeException('Invalid catalog');
        }

        $hits = array_slice($data['hits'], 0, $limit);
        $ids = array_values(array_filter(array_column($hits, 'project_id'), [Plan::class, 'validId']));
        if (!$ids) {
            return ['items' => [], 'total' => 0];
        }
        // The search index can disagree with current project metadata.
        $projects = array_column($this->get('projects', ['ids' => json_encode($ids)]), 'server_side', 'id');
        $items = [];
        foreach ($hits as $hit) {
            $id = $hit['project_id'] ?? null;
            if (!Plan::validId($id) || !in_array($projects[$id] ?? null, self::sides($loader), true)
                || !in_array($hit['server_side'] ?? null, self::sides($loader), true)
                || !is_string($hit['title'] ?? null)) {
                continue;
            }
            $text = fn (string $key) => is_string($hit[$key] ?? null) ? $hit[$key] : null;
            $icon = $text('icon_url');
            $items[$id] = [
                'id' => $id, 'title' => $hit['title'], 'description' => $text('description') ?? '',
                'icon' => $icon && str_starts_with($icon, 'https://cdn.modrinth.com/') ? $icon : null,
                'author' => $text('author'), 'downloads' => (int) ($hit['downloads'] ?? 0), 'modified' => $text('date_modified'),
            ];
        }

        return ['items' => $items, 'total' => (int) ($data['total_hits'] ?? count($items))];
    }
}
