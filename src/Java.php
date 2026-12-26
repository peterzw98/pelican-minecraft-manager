<?php

namespace MinecraftManager;

use DomainException;
use Illuminate\Support\Facades\Cache;

/** Neither catalog tells which Java a file needs, but every compiled class does. */
final class Java
{
    private const SAMPLE = 2097152;

    /** Java version of a Docker image, or null if its name does not tell. */
    public static function version(string $image): ?int
    {
        return preg_match('/(?:java|jdk|jre|temurin|corretto)\D{0,2}(\d{1,2})(?!\d)/i', $image, $match) ? (int) $match[1] : null;
    }

    /** Refuses files that the server could not load. A file or image that does not tell its version is accepted. */
    public static function check(array $entries, string $image, string $loader, bool $switch = false): void
    {
        $java = self::version($image);
        foreach ($java === null ? [] : $entries as $file) {
            try {
                $needs = $file['enabled'] ? self::needs($file, $loader) : 0;
            } catch (DomainException) {
                // Too many files to list. That says nothing about Java, and the download is verified separately.
                continue;
            }
            if ($needs > $java) {
                throw new DomainException("{$file['title']} braucht in der Version {$file['number']} Java $needs. ".($switch
                    ? "Nach dem Wechsel läuft der Server mit Java $java. Entferne den Eintrag zuerst."
                    : "Der Server läuft mit Java $java. Wähle unter Startup ein Image mit Java $needs oder lade selbst eine ältere Version hoch."));
            }
        }
    }

    /** Java version a remote file was compiled for, 0 if unknown. Published files never change, so the answer is kept. */
    public static function needs(array $file, string $loader): int
    {
        return Cache::remember("mm:java:$loader:{$file['hash']}", 2592000, function () use ($file, $loader) {
            $entries = Download::directory($file['url'], $file['size']);
            foreach (['paper' => ['paper-plugin.yml', 'plugin.yml'], 'fabric' => ['fabric.mod.json']][$loader] ?? [] as $name) {
                if (isset($entries[$name])) {
                    $main = self::main($name, (string) Download::read($file['url'], $file['size'], $entries[$name], 1048576));
                    if ($class = $entries[strtr($main, '.', '/').'.class'] ?? null) {
                        return self::compiled((string) Download::read($file['url'], $file['size'], $class, 4194304));
                    }
                }
            }

            return self::usual($file, $entries);
        });
    }

    /** Class the server loads first. Bundled libraries may be older or newer than the plugin itself. */
    public static function main(string $name, string $text): string
    {
        if ($name !== 'fabric.mod.json') {
            return preg_match('/^main:\s*["\']?([\w.$]+)/m', $text, $match) ? $match[1] : '';
        }
        $points = json_decode($text, true)['entrypoints'] ?? [];
        $first = $points['main'][0] ?? $points['server'][0] ?? '';
        $first = is_array($first) ? $first['value'] ?? '' : $first;

        return is_string($first) ? explode('::', $first)[0] : '';
    }

    /** Java version from the header of a class file, 0 if it is none. */
    public static function compiled(string $class): int
    {
        return str_starts_with($class, "\xCA\xFE\xBA\xBE") && strlen($class) >= 8 ? max(0, unpack('n', $class, 6)[1] - 44) : 0;
    }

    /**
     * Forge, NeoForge and some Fabric files do not name a main class, so the most frequent version counts.
     * shortcut: reads only the first 2 MiB of classes, look for the @Mod annotation if that ever misjudges a file.
     */
    private static function usual(array $file, array $entries): int
    {
        // Folders below META-INF hold variants for newer Java versions.
        $classes = array_filter($entries, fn ($name) => str_ends_with($name, '.class') && !str_starts_with($name, 'META-INF/'), ARRAY_FILTER_USE_KEY);
        if (!$classes) {
            return 0;
        }
        $start = min(array_column($classes, 'offset'));
        $data = Download::request($file['url'], $start, min($file['size'], $start + self::SAMPLE) - 1);
        $versions = array_filter(array_map(fn ($class) => self::compiled((string) Download::unpacked(
            substr($data, $class['offset'] - $start, 1054 + $class['packed']), $class, 4194304)), $classes));
        $count = array_count_values($versions);
        arsort($count);

        return (int) array_key_first($count);
    }
}
