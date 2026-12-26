<?php

namespace MinecraftManager;

final class Paper
{
    public static function enabled(array $approved, string $uuid, array $tags): bool
    {
        return $uuid !== '' && in_array($uuid, $approved, true) && in_array('minecraft', $tags, true);
    }

    public static function version(array $vars): ?string
    {
        $version = $vars['MINECRAFT_VERSION'] ?? null;
        if (($vars['PROJECT'] ?? null) !== 'paper' || !is_string($version)) {
            return null;
        }

        return preg_match('/\A\d{1,2}\.\d{1,2}(?:\.\d{1,2})?\z/', $version) ? $version : null;
    }

    public static function jars(array $files): array
    {
        if (!array_is_list($files)) {
            throw new \UnexpectedValueException('Invalid directory');
        }

        $names = [];
        foreach ($files as $file) {
            $name = $file['name'] ?? null;
            if (($file['file'] ?? false) === true && ($file['symlink'] ?? true) === false
                && is_string($name) && preg_match('~\A[^/\\\\\x00-\x1f]+\.jar\z~i', $name)) {
                $names[] = $name;
            }
        }
        natcasesort($names);

        return array_values($names);
    }

    /** Reduces a title or file name to the bare plugin name, e.g. "LuckPerms-Bukkit-5.4.jar" to "luckperms". */
    public static function name(string $text): string
    {
        $text = preg_replace('/\.jar\z/i', '', $text);
        $text = preg_replace('/(?<=.)(?:[-_ +.]v?\d.*|(?<=[a-z])\d+\..*)\z/i', '', $text);
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        while (count($words) > 1 && in_array(end($words), ['bukkit', 'spigot', 'paper', 'folia', 'fabric', 'forge', 'neoforge', 'mc', 'all', 'release', 'plugin'], true)) {
            array_pop($words);
        }

        return implode('', $words);
    }

    /** First file that appears to be one of the named plugins. */
    public static function duplicate(array $jars, array $names): ?string
    {
        $names = array_filter(array_map([self::class, 'name'], $names));
        foreach ($jars as $jar) {
            if (in_array(self::name($jar), $names, true)) {
                return $jar;
            }
        }

        return null;
    }

    public static function release(array $versions, string $project, string $game, string $loader = 'paper'): ?array
    {
        foreach ($versions as $v) {
            if (($v['project_id'] ?? null) !== $project || ($v['version_type'] ?? null) !== 'release'
                || !is_array($v['game_versions'] ?? null) || !in_array($game, $v['game_versions'], true)
                || !is_array($v['loaders'] ?? null) || !in_array($loader, $v['loaders'], true)
                || !is_array($v['files'] ?? null)) {
                continue;
            }

            foreach ($v['files'] as $file) {
                if (($file['primary'] ?? false) === true && is_string($file['filename'] ?? null)
                    && str_ends_with(strtolower($file['filename']), '.jar')) {
                    return $v;
                }
            }
        }

        return null;
    }
}
