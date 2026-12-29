<?php

namespace MinecraftManager;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\{Cache, Http};
use RuntimeException;

/** Stable versions published by the vendors, newest first. */
final class Versions
{
    /** Oldest version offered. Older installers differ too much from the current eggs. */
    private const OLDEST = '1.16.5';

    /** Many modpacks still need this older version. */
    private const CLASSIC = '1.12.2';

    /** Forge builds before 14.23.5.2856 let players run code on the server through the chat (CVE-2021-44228), the next ones had problems with the log. */
    private const CLASSIC_BUILD = '14.23.5.2860';

    private static function get(string $url, bool $json = true): mixed
    {
        return Cache::remember('mm:versions:'.hash('sha256', $url), 1800, function () use ($url, $json) {
            $response = Http::withUserAgent(Modrinth::AGENT)->withoutRedirecting()->connectTimeout(3)->timeout(10)->get($url);
            $data = $json ? $response->json() : $response->body();
            if (!$response->ok() || !$data) {
                throw new RuntimeException('Version list unavailable');
            }

            return $data;
        });
    }

    private static function sort(array $versions): array
    {
        $versions = array_values(array_unique($versions));
        usort($versions, fn ($a, $b) => version_compare($b, $a));

        return $versions;
    }

    /** @return string[] */
    public static function games(string $kind): array
    {
        $games = match ($kind) {
            'paper' => array_merge(...array_values(self::get('https://fill.papermc.io/v3/projects/paper')['versions'])),
            'purpur' => self::distinct(self::get('https://api.purpurmc.org/v2/purpur')['versions']),
            'vanilla' => array_keys(self::releases()),
            'spigot' => self::spigot(),
            'fabric' => array_column(array_filter(self::get('https://meta.fabricmc.net/v2/versions/game'), fn ($v) => $v['stable']), 'version'),
            'quilt' => array_column(array_filter(self::get('https://meta.quiltmc.org/v3/versions/game'), fn ($v) => $v['stable']), 'version'),
            'forge' => array_map(fn ($v) => explode('-', $v)[0], self::forge()),
            'neoforge' => array_map(self::neoforgeGame(...), self::neoforge()),
        };
        $oldest = $kind === 'purpur' ? '1.17' : self::OLDEST;

        return self::sort(array_filter($games, fn ($game) => LoaderProfiles::valid($game)
            && (version_compare($game, $oldest, '>=') || ($kind === 'forge' && $game === self::CLASSIC))
            && isset(self::releases()[$game])));
    }

    /**
     * The Purpur egg silently installs the newest version if the name of the wanted one is part of another,
     * for example 1.21.1 of 1.21.10. That could upgrade a world for good.
     */
    public static function distinct(array $versions): array
    {
        return array_filter($versions, fn ($version) => count(array_filter($versions, fn ($other) => str_contains($other, $version))) === 1);
    }

    /** Whether the Purpur egg would install another version than this one. */
    public static function ambiguous(string $game): bool
    {
        return !in_array($game, self::distinct(self::get('https://api.purpurmc.org/v2/purpur')['versions']), true);
    }

    /** @return string[] Versions with a build that can be installed. Paper also lists those that only have previews. */
    public static function finished(string $kind): array
    {
        $games = self::games($kind);
        if ($kind !== 'paper') {
            return $games;
        }

        return Cache::remember('mm:finished:'.hash('sha256', implode(' ', $games)), 1800, function () use ($games) {
            $finished = [];
            foreach (array_chunk($games, 8) as $part) {
                $answers = Http::pool(fn ($pool) => array_map(fn ($game) => $pool->as($game)->withUserAgent(Modrinth::AGENT)->withoutRedirecting()->connectTimeout(3)->timeout(10)
                    ->get("https://fill.papermc.io/v3/projects/paper/versions/$game/builds?channel=STABLE"), $part));
                foreach ($part as $game) {
                    if (!$answers[$game] instanceof Response || !$answers[$game]->ok()) {
                        throw new RuntimeException('Version list unavailable');
                    }
                    if (is_array($answers[$game]->json()) && $answers[$game]->json()) {
                        $finished[] = $game;
                    }
                }
            }

            return $finished;
        });
    }

    /** @return string[] Builds or loader versions. Empty if the software has none to choose from. */
    public static function builds(string $kind, string $game): array
    {
        if (!LoaderProfiles::valid($game)) {
            return [];
        }
        $builds = match ($kind) {
            'paper' => array_column(array_filter(self::get("https://fill.papermc.io/v3/projects/paper/versions/$game/builds"),
                fn ($build) => $build['channel'] === 'STABLE'), 'id'),
            'purpur' => self::get("https://api.purpurmc.org/v2/purpur/$game")['builds']['all'],
            'fabric' => array_column(array_column(self::get("https://meta.fabricmc.net/v2/versions/loader/$game"), 'loader'), 'version'),
            'forge' => array_map(fn ($v) => explode('-', $v)[1], array_filter(self::forge(),
                fn ($v) => str_starts_with($v, "$game-") && self::safe($game, explode('-', $v)[1]) === explode('-', $v)[1])),
            'neoforge' => array_filter(self::neoforge(), fn ($v) => self::neoforgeGame($v) === $game),
            default => [],
        };

        return self::sort(array_filter(array_map(strval(...), $builds), fn ($build) => preg_match('/\A\d[\d.]{0,20}\z/', $build)));
    }

    /** Build to install instead of this one, usually the same. Mods for Forge 1.12.2 run on every later build. */
    public static function safe(string $game, string $build): string
    {
        return $game === self::CLASSIC && version_compare($build, self::CLASSIC_BUILD, '<') ? self::CLASSIC_BUILD : $build;
    }

    public static function check(string $kind, string $game, string $build): void
    {
        if (!in_array($game, self::games($kind), true)) {
            throw new Problem('software_game', ['name' => LoaderProfiles::KINDS[$kind]['name'], 'game' => $game]);
        }
        if (LoaderProfiles::KINDS[$kind]['build'] && !in_array($build, self::builds($kind, $game), true)) {
            throw new Problem('software_build', ['name' => LoaderProfiles::KINDS[$kind]['name'], 'build' => $build, 'game' => $game]);
        }
    }

    /** The Quilt egg always installs this loader. */
    public static function quiltLoader(): string
    {
        return self::sort(array_filter(array_column(self::get('https://meta.quiltmc.org/v3/versions/loader'), 'version'),
            fn ($version) => preg_match('/\A\d[\d.]*\z/', $version)))[0];
    }

    /** Java version Mojang ships with this Minecraft version. */
    public static function java(string $game): int
    {
        $url = self::releases()[$game] ?? throw new Problem('game_unknown', ['game' => $game]);
        $java = self::get($url)['javaVersion']['majorVersion'] ?? 8;

        return (int) $java;
    }

    /** Archive of the game with its pictures. An unknown version gets those of the newest one. */
    public static function client(string $game): array
    {
        $releases = self::releases();
        $file = self::get($releases[$game] ?? reset($releases))['downloads']['client'];
        if (!str_starts_with($file['url'], 'https://piston-data.mojang.com/') || !preg_match('/\A[0-9a-f]{40}\z/', $file['sha1']) || $file['size'] > 157286400) {
            throw new Problem('game_unknown', ['game' => $game]);
        }

        return ['url' => $file['url'], 'size' => $file['size'], 'hash' => $file['sha1']];
    }

    /** 21.1.268 belongs to Minecraft 1.21.1, 26.4.1.5 to 26.4.1. */
    public static function neoforgeGame(string $build): string
    {
        $parts = explode('.', $build);
        $game = (int) $parts[0] >= 26 ? array_slice($parts, 0, 3) : ['1', ...array_slice($parts, 0, 2)];

        return implode('.', end($game) === '0' ? array_slice($game, 0, -1) : $game);
    }

    /** @return array<string, string> Address of the version details by version. */
    private static function releases(): array
    {
        $versions = array_filter(self::get('https://piston-meta.mojang.com/mc/game/version_manifest_v2.json')['versions'],
            fn ($v) => $v['type'] === 'release' && str_starts_with($v['url'], 'https://piston-meta.mojang.com/'));

        return array_column($versions, 'url', 'id');
    }

    /** @return string[] */
    private static function spigot(): array
    {
        preg_match_all('~"([\d.]+)\.json"~', self::get('https://hub.spigotmc.org/versions/', false), $found);

        return $found[1];
    }

    private static function forge(): array
    {
        preg_match_all('~<version>([\d.]+-[\d.]+)</version>~', self::get('https://maven.minecraftforge.net/net/minecraftforge/forge/maven-metadata.xml', false), $found);

        return $found[1];
    }

    private static function neoforge(): array
    {
        return array_filter(self::get('https://maven.neoforged.net/api/maven/versions/releases/net/neoforged/neoforge')['versions'],
            fn ($v) => preg_match('/\A\d+(\.\d+){2,3}\z/', $v) && version_compare($v, '20.2', '>='));
    }
}
