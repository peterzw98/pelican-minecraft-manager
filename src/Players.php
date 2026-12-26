<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use DomainException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class Players
{
    /** Folders for saved player data, before and since Minecraft 26.1. */
    private const DATA = ['playerdata', 'players/data'];

    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9_]{3,16}\z/', $name) === 1;
    }

    private static function uuid(mixed $uuid): ?string
    {
        return is_string($uuid) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $uuid) ? strtolower($uuid) : null;
    }

    /**
     * @param  array<string, array>  $lists  Decoded files by name
     * @param  array<string, string>  $saved  Time of the last save by UUID
     * @return array<string, array<string, mixed>>
     */
    public static function merge(array $lists, array $saved): array
    {
        $players = [];
        $add = function (mixed $entry, array $values) use (&$players) {
            if ($uuid = self::uuid($entry['uuid'] ?? null)) {
                $players[$uuid] = $values + ($players[$uuid] ?? ['uuid' => $uuid, 'name' => null, 'whitelisted' => false, 'operator' => false,
                    'banned' => false, 'reason' => null, 'saved' => null]);
                $players[$uuid]['name'] ??= self::validName($entry['name'] ?? null) ? $entry['name'] : null;
            }
        };
        foreach ($lists['usercache.json'] ?? [] as $entry) {
            $add($entry, []);
        }
        foreach ($lists['whitelist.json'] ?? [] as $entry) {
            $add($entry, ['whitelisted' => true]);
        }
        foreach ($lists['ops.json'] ?? [] as $entry) {
            $add($entry, ['operator' => true]);
        }
        foreach ($lists['banned-players.json'] ?? [] as $entry) {
            $add($entry, ['banned' => true, 'reason' => is_string($entry['reason'] ?? null) ? mb_substr($entry['reason'], 0, 200) : null]);
        }
        foreach ($saved as $uuid => $time) {
            $add(['uuid' => $uuid], ['saved' => $time]);
        }

        return $players;
    }

    /** Main world as set in server.properties. */
    private static function world(DaemonFileRepository $fs, array $root): ?string
    {
        $world = 'world';
        if (in_array('server.properties', $root, true)) {
            $world = Properties::parse($fs->getContent('/server.properties', 262144))['level-name'] ?? $world;
        }

        return !str_contains($world, '..') && in_array($world, $root, true) ? $world : null;
    }

    private static function folder(DaemonFileRepository $fs, string $world): ?string
    {
        foreach (self::DATA as $folder) {
            $parent = '/'.$world;
            foreach (explode('/', $folder) as $component) {
                if (!collect($fs->getDirectory($parent))->contains(fn ($entry) => $entry['name'] === $component && $entry['directory'] && !$entry['symlink'])) {
                    continue 2;
                }
                $parent .= '/'.$component;
            }

            return $parent;
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function list(Server $server): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $root = array_column($fs->getDirectory('/'), 'name');
        $lists = $saved = [];
        foreach (['usercache.json', 'whitelist.json', 'ops.json', 'banned-players.json'] as $file) {
            if (in_array($file, $root, true)) {
                $data = json_decode($fs->getContent("/$file", 4194304), true);
                $lists[$file] = is_array($data) ? array_filter($data, is_array(...)) : [];
            }
        }
        $world = self::world($fs, $root);
        if ($world !== null && $folder = self::folder($fs, $world)) {
            foreach ($fs->getDirectory($folder) as $entry) {
                if (str_ends_with($entry['name'], '.dat')) {
                    $saved[substr($entry['name'], 0, -4)] = $entry['modified'];
                }
            }
        }

        return self::merge($lists, $saved);
    }

    /** Last saved state of a player. While someone is online, the real values may be newer. */
    public static function details(Server $server, string $uuid): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $world = self::world($fs, array_column($fs->getDirectory('/'), 'name'));
        $folder = $world === null ? null : self::folder($fs, $world);
        if (!self::uuid($uuid) || $folder === null) {
            throw new DomainException('Für diesen Spieler sind keine Daten gespeichert.');
        }
        try {
            return self::describe(Nbt::read($fs->getContent("$folder/$uuid.dat", 4194304)));
        } catch (Throwable) {
            throw new DomainException('Die gespeicherten Daten dieses Spielers sind nicht lesbar.');
        }
    }

    public static function describe(array $data): array
    {
        $groups = ['hotbar' => [], 'inventory' => [], 'armor' => [], 'offhand' => [], 'ender' => [], 'other' => []];
        $item = function (mixed $item, string $group) use (&$groups) {
            if (is_array($item) && is_string($item['id'] ?? null)) {
                $slot = $item['Slot'] ?? null;
                $groups[$group][] = ['slot' => $slot, 'id' => $item['id'], 'count' => (int) ($item['count'] ?? $item['Count'] ?? 1)];
            }
        };
        foreach ($data['Inventory'] ?? [] as $entry) {
            $slot = $entry['Slot'] ?? null;
            $item($entry, match (true) {
                !is_int($slot) => 'other',
                $slot >= 0 && $slot <= 8 => 'hotbar',
                $slot >= 9 && $slot <= 35 => 'inventory',
                $slot >= 100 && $slot <= 103 => 'armor',
                $slot === -106 => 'offhand',
                default => 'other',
            });
        }
        // Armor moved into its own field with Minecraft 1.21.5.
        foreach ($data['equipment'] ?? [] as $slot => $entry) {
            $item($entry, $slot === 'offhand' ? 'offhand' : 'armor');
        }
        foreach ($data['EnderItems'] ?? [] as $entry) {
            $item($entry, 'ender');
        }
        $number = fn (string $key) => is_int($data[$key] ?? null) || is_float($data[$key] ?? null) ? $data[$key] : null;

        return [
            'health' => $number('Health'), 'food' => $number('foodLevel'), 'level' => $number('XpLevel'), 'mode' => $number('playerGameType'),
            'position' => array_map(fn ($value) => (int) floor((float) $value), array_slice(array_filter((array) ($data['Pos'] ?? []), is_numeric(...)), 0, 3)),
            'dimension' => is_string($data['Dimension'] ?? null) ? $data['Dimension'] : null, 'items' => array_filter($groups),
        ];
    }

    /** Command for the console. Names are checked, because a line break would start a second command. */
    public static function command(string $action, string $name, ?string $reason = null): string
    {
        if (!self::validName($name)) {
            throw new DomainException('Dieser Spielername ist ungültig.');
        }
        $reason = trim(mb_substr(preg_replace('/[\p{C}\s]+/u', ' ', $reason ?? '') ?? '', 0, 100));

        return match ($action) {
            'whitelist_add' => "whitelist add $name",
            'whitelist_remove' => "whitelist remove $name",
            'op' => "op $name",
            'deop' => "deop $name",
            'ban' => trim("ban $name $reason"),
            'pardon' => "pardon $name",
            'kick' => trim("kick $name $reason"),
        };
    }

    /** Names from the newest answer to the "list" command, or null if there is none. */
    public static function online(array $lines): ?array
    {
        foreach (array_reverse($lines) as $line) {
            $line = preg_replace('/\x1b\[[0-9;]*m|§./u', '', (string) $line);
            if (preg_match('/There are \d+ of a max(?:imum)? of \d+ players online:\s*(.*)$/', $line, $match)) {
                return array_values(array_filter(array_map(trim(...), explode(',', $match[1])), self::validName(...)));
            }
        }

        return null;
    }

    public static function log(Server $server): array
    {
        return (array) Http::daemon($server->node)->get("/api/servers/$server->uuid/logs", ['size' => 40])->throw()->json('data');
    }
}
