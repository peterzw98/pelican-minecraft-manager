<?php

namespace MinecraftManager;

use DomainException;
use Illuminate\Support\Facades\{Cache, Http};
use RuntimeException;

/** Downloads from the catalogs in pieces, so that large files survive the time limit of a single job. */
final class Download
{
    private const PIECE = 16777216;

    public static function algorithm(string $hash): string
    {
        return strlen($hash) === 40 ? 'sha1' : 'sha512';
    }

    /** CurseForge hands out addresses that lead to its file server, which is the only redirect followed. */
    private static function address(string $url): string
    {
        if (!str_starts_with($url, 'https://edge.forgecdn.net/')) {
            return $url;
        }

        return Cache::remember('mm:address:'.sha1($url), 60, function () use ($url) {
            $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(10)->withUserAgent(Modrinth::AGENT)
                ->withHeaders(array_filter(['x-api-key' => CurseForge::key()]))->head($url);
            if (in_array($response->status(), [401, 403], true)) {
                throw new DomainException('CurseForge verlangt für diesen Download einen gültigen API-Schlüssel.');
            }
            $target = $response->header('Location');
            if (!$response->redirect() || !preg_match('~\Ahttps://mediafilez\.forgecdn\.net/files/[^\\\\\s]+\z~D', $target)) {
                throw new RuntimeException('Download address');
            }

            return $target;
        });
    }

    private static function request(string $url, int $from, int $to, ?string $file = null): string
    {
        $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(30)->withUserAgent(Modrinth::AGENT)
            ->withHeaders(['Range' => "bytes=$from-$to"])
            ->withOptions(['decode_content' => false, 'progress' => static function ($total, $received) use ($from, $to) {
                if (max($total, $received) > $to - $from + 1) {
                    throw new RuntimeException('Size');
                }
            }])->get(self::address($url));
        $body = $response->body();
        // Small files may arrive complete even though a range was requested.
        if (!in_array($response->status(), $from === 0 ? [200, 206] : [206], true) || strlen($body) !== $to - $from + 1) {
            throw new RuntimeException('Download incomplete');
        }

        return $body;
    }

    public static function path(array $file): string
    {
        return sys_get_temp_dir().'/mm-'.substr($file['hash'], 0, 40);
    }

    /** Continues the download until the given time. Returns the verified local file, or null if there is more to load. */
    public static function file(array $file, float $until): ?string
    {
        $path = self::path($file);
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : 0;
        if ($size > $file['size']) {
            unlink($path);
            $size = 0;
        }
        while ($size < $file['size']) {
            if (microtime(true) > $until) {
                return null;
            }
            $body = self::request($file['url'], $size, min($size + self::PIECE, $file['size']) - 1);
            if (file_put_contents($path, $body, FILE_APPEND | LOCK_EX) !== strlen($body)) {
                @unlink($path);
                throw new RuntimeException('Panel disk full');
            }
            $size += strlen($body);
        }
        if (!hash_equals($file['hash'], hash_file(self::algorithm($file['hash']), $path))) {
            unlink($path);
            throw new RuntimeException('Checksum');
        }

        return $path;
    }

    /** Some programs always store sizes in the Zip64 field, even those of small files. */
    private static function large(array $entry, string $extra): array
    {
        for ($at = 0; $at + 4 <= strlen($extra); $at += 4 + $field['length']) {
            $field = unpack('vid/vlength', $extra, $at);
            if ($field['id'] !== 1) {
                continue;
            }
            $values = str_split(substr($extra, $at + 4, $field['length']), 8);
            foreach (['size', 'packed', 'offset'] as $key) {
                if ($entry[$key] === 0xFFFFFFFF && strlen($values[0] ?? '') === 8) {
                    $entry[$key] = unpack('P', array_shift($values))[1];
                }
            }
        }

        return $entry;
    }

    /**
     * Reads the manifest and the list of contents of a remote pack without loading all of it.
     * The complete archive is verified against its checksum before anything is installed.
     *
     * @param  ?string  $index  Name of the manifest, null for an archive without one
     * @return array{manifest: array, entries: array<string, int>} File sizes by name
     */
    public static function contents(string $url, int $size, ?string $index = 'modrinth.index.json'): array
    {
        $tail = self::request($url, max(0, $size - 65557), $size - 1);
        $end = strrpos($tail, "PK\x05\x06");
        if ($end === false || strlen($tail) < $end + 22) {
            throw new DomainException('Das Pack-Archiv ist ungültig.');
        }
        ['count' => $count, 'length' => $length, 'start' => $start] = unpack('vcount/Vlength/Vstart', $tail, $end + 10);
        if ($count > 20000 || $length > 8388608 || $length < 46 || $start + $length > $size) {
            throw new DomainException('Das Pack-Archiv enthält zu viele Dateien.');
        }
        $directory = self::request($url, $start, $start + $length - 1);
        $entries = $found = [];
        for ($at = 0, $i = 0; $i < $count; $i++) {
            if (substr($directory, $at, 4) !== "PK\x01\x02" || strlen($directory) < $at + 46) {
                throw new DomainException('Das Pack-Archiv ist ungültig.');
            }
            $entry = unpack('vmethod/x8/Vpacked/Vsize/vname/vextra/vcomment/x8/Voffset', $directory, $at + 10);
            $name = substr($directory, $at + 46, $entry['name']);
            $entry = self::large($entry, substr($directory, $at + 46 + $entry['name'], $entry['extra']));
            $at += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
            if ($name === $index) {
                $found = $entry;
            } elseif (!str_ends_with($name, '/')) {
                $entries[$name] = $entry['size'];
            }
        }
        if ($index === null) {
            return ['manifest' => [], 'entries' => $entries];
        }
        if (!$found || $found['size'] > 4194304 || $found['packed'] > 4194304) {
            throw new DomainException('Das Pack enthält kein gültiges Manifest.');
        }
        $local = self::request($url, $found['offset'], min($size, $found['offset'] + 30 + 1024 + $found['packed']) - 1);
        $header = unpack('vname/vextra', $local, 26);
        $body = substr($local, 30 + $header['name'] + $header['extra'], $found['packed']);
        $json = $found['method'] === 8 ? @gzinflate($body, 4194304) : $body;
        $manifest = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($manifest)) {
            throw new DomainException('Das Pack enthält kein gültiges Manifest.');
        }

        return compact('manifest', 'entries');
    }
}
