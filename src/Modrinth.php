<?php

namespace MinecraftManager;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

final class Modrinth
{
    private function get(string $path, array $params): array
    {
        $key = 'mm:v2:'.hash('sha256', serialize([$path, $params]));

        return Cache::remember($key, 300, function () use ($path, $params) {
            if (Cache::has('mm:cooldown') || !RateLimiter::attempt('mm:provider', 180, fn () => true)) {
                throw new RuntimeException('Request limit');
            }

            $response = Http::withUserAgent('Pelican-MinecraftManager/0.1.0')
                ->acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(4)
                ->get('https://api.modrinth.com/v2/'.$path, $params);

            if ($response->status() === 429) {
                $retry = $response->header('Retry-After');
                $seconds = is_numeric($retry) ? (int) $retry : (int) strtotime((string) $retry) - time();
                Cache::put('mm:cooldown', true, max(60, $seconds, (int) $response->header('X-Ratelimit-Reset')));
            }
            if (!$response->ok() || !is_array($data = $response->json())) {
                throw new RuntimeException('Catalog unavailable');
            }

            return $data;
        });
    }

    public function search(string $query, string $game): array
    {
        $data = $this->get('search', [
            'query' => $query,
            'facets' => json_encode([['categories:paper'], ['versions:'.$game], ['server_side:required', 'server_side:optional']]),
            'limit' => 5,
        ]);
        if (!is_array($data['hits'] ?? null)) {
            throw new RuntimeException('Invalid catalog');
        }

        $results = [];
        foreach (array_slice($data['hits'], 0, 5) as $hit) {
            $id = $hit['project_id'] ?? null;
            if (!is_string($id) || !preg_match('/\A[A-Za-z0-9]{1,32}\z/', $id)
                || !in_array($hit['server_side'] ?? null, ['required', 'optional'], true)
                || !is_string($hit['title'] ?? null)) {
                continue;
            }

            $versions = $this->get("project/$id/version", [
                'loaders' => '["paper"]',
                'game_versions' => json_encode([$game]),
            ]);
            $release = Paper::release($versions, $id, $game);
            if ($release && is_string($release['version_number'] ?? null)) {
                $results[] = [
                    'id' => $id,
                    'title' => $hit['title'],
                    'description' => is_string($hit['description'] ?? null) ? $hit['description'] : '',
                    'version' => $release['version_number'],
                ];
            }
        }

        return $results;
    }
}
