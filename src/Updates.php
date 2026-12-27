<?php

namespace MinecraftManager;

use Illuminate\Support\Facades\Cache;

/** Looks for newer releases of the managed plugins and mods. */
final class Updates
{
    /** Hangar and CurseForge have to be asked for every entry, which would take too long for more. */
    private const SINGLE = 10;

    private static function key(array $inventory, string $game, string $loader): string
    {
        return 'mm:updates:'.hash('sha256', serialize([array_column($inventory, 'version', 'id'), $game, $loader]));
    }

    /** Result of the last search without asking a catalog. */
    public static function known(array $inventory, ?string $game, ?string $loader): ?array
    {
        return $game && $loader && $inventory ? Cache::get(self::key($inventory, $game, $loader)) : null;
    }

    /** @return array{found: array<string, array{title: string, old: string, new: string}>, open: int} "open" counts entries that could not be checked */
    public static function find(array $inventory, string $game, string $loader): array
    {
        return Cache::remember(self::key($inventory, $game, $loader), 1800, function () use ($inventory, $game, $loader) {
            $found = $single = [];
            $open = 0;
            $listed = array_filter($inventory, fn ($entry) => Plan::source($entry['id']) === Modrinth::class);
            $latest = $listed ? rescue(fn () => app(Modrinth::class)->get('version_files/update', [], ['algorithm' => 'sha512', 'hashes' => array_column($listed, 'hash'),
                'loaders' => LoaderProfiles::labels($loader), 'game_versions' => [$game]]), null, false) : [];
            foreach ($inventory as $id => $entry) {
                if (!isset($listed[$id])) {
                    $single[] = $entry;
                } elseif ($latest === null) {
                    $open++;
                } elseif ($version = $latest[$entry['hash']] ?? null) {
                    if (!Paper::release([$version], (string) $entry['id'], $game, $loader)) {
                        // The newest file is a beta, so the newest stable one has to be looked up.
                        $single[] = $entry;
                    } elseif ($version['id'] !== $entry['version']) {
                        $found[(string) $entry['id']] = ['title' => $entry['title'], 'old' => $entry['number'], 'new' => (string) ($version['version_number'] ?? '')];
                    }
                }
            }
            $open += max(0, count($single) - self::SINGLE);
            foreach (array_slice($single, 0, self::SINGLE) as $entry) {
                try {
                    $release = app(Plan::source($entry['id']))->resolve((string) $entry['id'], null, $game, $loader);
                    if ($release['version'] !== $entry['version']) {
                        $found[(string) $entry['id']] = ['title' => $entry['title'], 'old' => $entry['number'], 'new' => $release['number']];
                    }
                } catch (Problem $e) {
                    // Without a release for this server there is nothing to update to.
                    $open += $e->data()['key'] === 'throttled' ? 1 : 0;
                } catch (\Throwable) {
                    $open++;
                }
            }

            return compact('found', 'open');
        });
    }
}
