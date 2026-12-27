<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use GdImage;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\{Cache, Http};
use Throwable;

final class Players
{
    /** Folders for saved player data, before and since Minecraft 26.1. */
    private const DATA = ['playerdata', 'players/data'];

    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9_]{3,16}\z/', $name) === 1;
    }

    public static function uuid(mixed $uuid): ?string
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
        $world = Worlds::active($fs, $root);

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
            throw new Problem('player_none');
        }
        try {
            return self::describe(Nbt::read($fs->getContent("$folder/$uuid.dat", 4194304)));
        } catch (Throwable) {
            throw new Problem('player_unreadable');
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
            $item(is_array($entry) ? ['Slot' => $slot] + $entry : $entry, $slot === 'offhand' ? 'offhand' : 'armor');
        }
        foreach ($data['EnderItems'] ?? [] as $entry) {
            $item($entry, 'ender');
        }
        $number = fn (string $key) => is_int($data[$key] ?? null) || is_float($data[$key] ?? null) ? $data[$key] : null;

        return [
            'health' => $number('Health'), 'food' => $number('foodLevel'), 'level' => $number('XpLevel'), 'progress' => $number('XpP'), 'mode' => $number('playerGameType'),
            'position' => array_map(fn ($value) => (int) floor((float) $value), array_slice(array_filter((array) ($data['Pos'] ?? []), is_numeric(...)), 0, 3)),
            'dimension' => is_string($data['Dimension'] ?? null) ? $data['Dimension'] : null, 'items' => array_filter($groups),
        ];
    }

    /** Last visits of a player from the current log and the newest archived ones, newest first. */
    public static function visits(Server $server, string $name): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!collect($fs->getDirectory('/'))->contains(fn ($entry) => $entry['name'] === 'logs' && $entry['directory'] && !$entry['symlink'])) {
            return [];
        }
        $files = array_column(array_filter($fs->getDirectory('/logs'), fn ($entry) => $entry['file'] && !$entry['symlink'] && $entry['size'] <= 4194304), 'modified', 'name');
        $old = array_values(preg_grep('/\A\d{4}-\d\d-\d\d-\d+\.log\.gz\z/', array_keys($files)));
        natsort($old);
        $logs = [];
        foreach ([...array_slice($old, -5), ...(isset($files['latest.log']) ? ['latest.log'] : [])] as $file) {
            $text = rescue(fn () => $fs->getContent("/logs/$file", 4194304), '', false);
            $logs[] = $file === 'latest.log' ? [substr($files[$file], 0, 10), $text] : [substr($file, 0, 10), (string) @gzdecode($text, 33554432)];
        }

        return self::sessions($logs, $name);
    }

    /**
     * @param  array<int, array{string, string}>  $logs  Date and text, oldest first. The lines themselves only hold the time.
     * @return array<int, array{date: string, joined: string, left: ?string}>
     */
    public static function sessions(array $logs, string $name): array
    {
        $visits = [];
        foreach ($logs as [$date, $text]) {
            $open = false;
            // Chat and console messages carry a name in brackets before the text, so players cannot imitate these lines.
            preg_match_all('/^\[(?:\w+ )?(\d\d:\d\d):\d\d[^\]]*\] ?\[[^\]]*\](?: \[[^\]]*\])?: '.preg_quote($name, '/').' (joined|left) the game\r?$/m', $text, $lines, PREG_SET_ORDER);
            foreach ($lines as [, $time, $what]) {
                if ($what === 'joined') {
                    $visits[] = ['date' => $date, 'joined' => $time, 'left' => null];
                    $open = true;
                } elseif ($open) {
                    $visits[array_key_last($visits)]['left'] = $time;
                    $open = false;
                }
            }
        }

        return array_slice(array_reverse($visits), 0, 10);
    }

    /**
     * Pictures of the players, taken from the skins at Mojang. Players of a server without account check have none.
     *
     * @param  string[]  $uuids
     * @param  'head'|'body'  $part
     * @return array<string, string>
     */
    public static function heads(array $uuids, string $part = 'head'): array
    {
        $uuids = array_values(array_filter($uuids, fn ($uuid) => self::uuid($uuid) && $uuid[14] === '4'));
        $missing = array_values(array_filter($uuids, fn ($uuid) => !Cache::has("mm:$part:$uuid")));
        $load = fn (array $urls) => $urls ? Http::pool(fn ($pool) => array_map(fn ($key) => $pool->as($key)->withUserAgent(Modrinth::AGENT)->withoutRedirecting()
            ->connectTimeout(1)->timeout(2)->get($urls[$key]), array_keys($urls))) : [];
        $body = fn (mixed $response) => $response instanceof Response && $response->ok() && strlen($response->body()) <= 65536 ? $response->body() : '';
        $skins = $slim = [];
        foreach ($load(array_combine($missing, array_map(fn ($uuid) => 'https://sessionserver.mojang.com/session/minecraft/profile/'.str_replace('-', '', $uuid), $missing))) as $uuid => $response) {
            $properties = array_column((array) (json_decode($body($response), true)['properties'] ?? []), 'value', 'name');
            $skin = json_decode((string) base64_decode((string) ($properties['textures'] ?? '')), true)['textures']['SKIN'] ?? [];
            $url = $skin['url'] ?? '';
            $slim[$uuid] = ($skin['metadata']['model'] ?? '') === 'slim';
            if (is_string($url) && preg_match('~\Ahttps?://textures\.minecraft\.net/texture/([a-f0-9]{20,80})\z~', $url, $match)) {
                $skins[$uuid] = 'https://textures.minecraft.net/texture/'.$match[1];
            }
        }
        $images = $load($skins);
        foreach ($missing as $uuid) {
            $skin = $body($images[$uuid] ?? null);
            $image = $part === 'head' ? self::head($skin) : (($png = self::body($skin, $slim[$uuid] ?? false)) === null ? null : base64_encode($png));
            Cache::put("mm:$part:$uuid", $image ?? '', $image === null ? 3600 : 86400);
        }

        return array_filter(array_combine($uuids, array_map(fn ($uuid) => (string) Cache::get("mm:$part:$uuid"), $uuids)));
    }

    private static function skin(string $skin): ?GdImage
    {
        $size = $skin === '' ? false : @getimagesizefromstring($skin);
        if (!$size || $size[0] !== 64 || !in_array($size[1], [32, 64], true) || $size[2] !== IMAGETYPE_PNG || !($source = @imagecreatefromstring($skin))) {
            return null;
        }
        imagepalettetotruecolor($source);

        return $source;
    }

    /** Front of a whole player as PNG, 16 by 32 pixels. */
    public static function body(string $skin, bool $slim = false): ?string
    {
        if (!$source = self::skin($skin)) {
            return null;
        }
        $body = ItemModel::canvas(16, 32);
        imagealphablending($body, true);
        $arm = $slim ? 3 : 4;
        $old = imagesy($source) === 32;
        $layered = (imagecolorat($source, 0, 0) >> 24) !== 0;
        // Target, size and position in the skin, first the body and then the clothes on top. Skins of the old format have one arm and leg for both sides.
        foreach ([[4, 0, 8, 8, 8, 8], [4, 8, 8, 12, 20, 20], [4 - $arm, 8, $arm, 12, 44, 20], [4, 20, 4, 12, 4, 20],
            [12, 8, $arm, 12, ...($old ? [44, 20] : [36, 52])], [8, 20, 4, 12, ...($old ? [4, 20] : [20, 52])],
            ...($layered ? [[4, 0, 8, 8, 40, 8]] : []), ...($layered && !$old ? [[4, 8, 8, 12, 20, 36], [4 - $arm, 8, $arm, 12, 44, 36], [4, 20, 4, 12, 4, 36],
                [12, 8, $arm, 12, 52, 52], [8, 20, 4, 12, 4, 52]] : [])] as [$x, $y, $width, $height, $fromX, $fromY]) {
            imagecopy($body, $source, $x, $y, $fromX, $fromY, $width, $height);
        }

        return ItemModel::png($body);
    }

    /** Cuts the face and the hat layer out of a skin. */
    public static function head(string $skin): ?string
    {
        if (!$source = self::skin($skin)) {
            return null;
        }
        $head = imagecreatetruecolor(32, 32);
        imagecopyresized($head, $source, 0, 0, 8, 8, 32, 32, 8, 8);
        // Old skins without transparency have a filled hat area that the game ignores.
        if ((imagecolorat($source, 0, 0) >> 24) !== 0) {
            imagecopyresized($head, $source, 0, 0, 40, 8, 32, 32, 8, 8);
        }
        ob_start();
        imagepng($head);

        return 'data:image/png;base64,'.base64_encode(ob_get_clean());
    }

    /** Command for the console. Names are checked, because a line break would start a second command. */
    public static function command(string $action, string $name, ?string $reason = null): string
    {
        if (!self::validName($name)) {
            throw new Problem('player_name');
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
            if (preg_match('/^[>\s]*(?:\[[^\]]*\]\s*)*:?\s*There are \d+ of a max(?:imum)? of \d+ players online:\s*(.*)$/', $line, $match)) {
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
