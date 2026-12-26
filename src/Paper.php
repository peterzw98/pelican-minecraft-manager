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

    public static function release(array $versions, string $project, string $game): ?array
    {
        foreach ($versions as $v) {
            if (($v['project_id'] ?? null) !== $project || ($v['version_type'] ?? null) !== 'release'
                || !is_array($v['game_versions'] ?? null) || !in_array($game, $v['game_versions'], true)
                || !is_array($v['loaders'] ?? null) || !in_array('paper', $v['loaders'], true)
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
