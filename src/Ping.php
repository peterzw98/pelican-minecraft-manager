<?php

namespace MinecraftManager;

use App\Models\Server;
use Illuminate\Support\Facades\Cache;

/** Asks a Minecraft server for its players the way the server list of the game does. */
final class Ping
{
    private const LIMIT = 262144;

    /** @return array{online: int, max: int, players: array<string, string>}|null Names by UUID. The server only sends some of them if many are online. */
    public static function server(Server $server): ?array
    {
        $allocation = $server->allocation;
        if (!$allocation) {
            return null;
        }

        return Cache::remember("mm:ping:$server->uuid", 10, function () use ($server, $allocation) {
            $hosts = array_unique(array_filter([$allocation->ip, $server->node->fqdn], fn ($host) => !in_array($host, [null, '', '0.0.0.0', '::'], true)));
            foreach ($hosts as $host) {
                if ($answer = self::ask($host, $allocation->port)) {
                    return $answer;
                }
            }

            return [];
        }) ?: null;
    }

    public static function ask(string $host, int $port, float $timeout = 1.5): ?array
    {
        $address = str_contains($host, ':') ? "[$host]" : $host;
        $socket = @stream_socket_client("tcp://$address:$port", $code, $message, $timeout);
        if (!$socket) {
            return null;
        }
        $end = microtime(true) + $timeout;
        stream_set_timeout($socket, 0, 500000);
        fwrite($socket, self::request($host, $port));
        $answer = '';
        while (microtime(true) < $end && !feof($socket) && strlen($answer) <= self::LIMIT) {
            $answer .= (string) fread($socket, 8192);
            if ($text = self::unpack($answer)) {
                break;
            }
        }
        fclose($socket);

        return self::read($text ?? '');
    }

    public static function request(string $host, int $port): string
    {
        // -1 as protocol version means that only the status is wanted.
        $hello = "\x00\xFF\xFF\xFF\xFF\x0F".self::number(strlen($host)).$host.pack('n', $port)."\x01";

        return self::number(strlen($hello)).$hello."\x01\x00";
    }

    private static function number(int $value): string
    {
        $bytes = '';
        do {
            $byte = $value & 127;
            $value >>= 7;
            $bytes .= chr($value ? $byte | 128 : $byte);
        } while ($value);

        return $bytes;
    }

    private static function take(string $bytes, int &$at): ?int
    {
        for ($value = $shift = 0; $shift < 35; $shift += 7) {
            if (!isset($bytes[$at])) {
                return null;
            }
            $byte = ord($bytes[$at++]);
            $value |= ($byte & 127) << $shift;
            if ($byte < 128) {
                return $value;
            }
        }

        return null;
    }

    /** Text of a complete answer, otherwise null. */
    public static function unpack(string $bytes): ?string
    {
        $at = 0;
        $size = self::take($bytes, $at);
        if ($size === null || $size > self::LIMIT || strlen($bytes) < $at + $size || self::take($bytes, $at) !== 0) {
            return null;
        }
        $length = self::take($bytes, $at);

        return $length === null || strlen($bytes) < $at + $length ? null : substr($bytes, $at, $length);
    }

    public static function read(string $text): ?array
    {
        $players = json_decode($text, true)['players'] ?? null;
        if (!is_int($players['online'] ?? null) || !is_int($players['max'] ?? null)) {
            return null;
        }
        $names = [];
        foreach (is_array($players['sample'] ?? null) ? $players['sample'] : [] as $player) {
            // Plugins like to put advertising here.
            if (Players::validName($player['name'] ?? null) && ($id = Players::uuid($player['id'] ?? null))) {
                $names[$id] = $player['name'];
            }
        }

        return ['online' => max(0, $players['online']), 'max' => max(0, $players['max']), 'players' => $names];
    }
}
