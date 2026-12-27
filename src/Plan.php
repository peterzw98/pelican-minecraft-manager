<?php

namespace MinecraftManager;

final class Plan
{
    public const MAX_FILE = 536870912;
    public const MAX_TOTAL = 2147483648;
    private const MAX_ENTRIES = 100;

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A(?:[a-zA-Z0-9]{8}|(?:cf|hg)-[1-9]\d{0,9})\z/', $id) === 1;
    }

    /** @return class-string Catalog a project comes from */
    public static function source(string|int $id): string
    {
        return match (true) {
            CurseForge::owns($id) => CurseForge::class,
            Hangar::owns($id) => Hangar::class,
            default => Modrinth::class,
        };
    }

    public static function artifact(array $v, string $game, string $loader = 'paper'): array
    {
        $id = $v['project_id'] ?? null;
        $version = $v['id'] ?? null;
        if (!self::validId($id) || !self::validId($version) || !Paper::release([$v], $id, $game, $loader)
            || !is_string($v['version_number'] ?? null) || !is_array($v['dependencies'] ?? null)) {
            throw new Problem('no_release');
        }
        $files = array_filter($v['files'], fn ($f) => ($f['primary'] ?? false) === true);
        $file = reset($files);
        $url = $file['url'] ?? '';
        // CurseForge publishes nothing stronger than SHA-1.
        [$address, $kind, $length] = match (self::source($id)) {
            CurseForge::class => [CurseForge::address('jar'), 'sha1', 40],
            Hangar::class => [Hangar::address(), 'sha256', 64],
            default => ["~\Ahttps://cdn\.modrinth\.com/data/$id/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\.jar\z~D", 'sha512', 128],
        };
        $hash = $file['hashes'][$kind] ?? '';
        if (count($files) !== 1 || !is_string($url)
            || !preg_match($address, $url)
            || !is_int($file['size'] ?? null) || $file['size'] < 1 || $file['size'] > self::MAX_FILE
            || !is_string($hash) || !preg_match("/\A[a-f0-9]{{$length}}\z/", $hash)) {
            throw new Problem('file_refused');
        }
        $requires = $conflicts = [];
        foreach ($v['dependencies'] as $dep) {
            $type = $dep['dependency_type'] ?? '';
            if (in_array($type, ['optional', 'embedded'], true)) {
                continue;
            }
            $target = $dep['project_id'] ?? null;
            $pin = $dep['version_id'] ?? null;
            if (!self::validId($target) || ($pin !== null && !self::validId($pin))) {
                throw new Problem('dependency_project');
            }
            if ($type === 'incompatible') {
                $conflicts[] = $target;
            } elseif ($type === 'required' && !array_key_exists($target, $requires)) {
                $requires[$target] = $pin;
            } else {
                throw new Problem('dependency_unclear');
            }
        }

        return compact('id', 'version', 'url', 'requires', 'conflicts') + [
            'number' => $v['version_number'], 'size' => $file['size'], 'hash' => $hash,
            'enabled' => true,
        ];
    }

    /**
     * @param  callable(string, ?string, bool): array  $resolve  Finds the release of a project, the last argument tells if it is a dependency
     * @param  ?callable(string): string  $title  Finds the name of a project
     */
    public static function change(array $before, string $action, string $id, callable $resolve, ?callable $title = null): array
    {
        if (!self::validId($id)) {
            throw new Problem('project_unknown');
        }
        $after = $before;
        if ($action === 'install') {
            $pending = [[$id, null]];
            $first = true;
            while ($pending) {
                [$key, $pin] = array_pop($pending);
                if (!$first && isset($after[$key])) {
                    if ($pin !== null && $after[$key]['version'] !== $pin) {
                        throw new Problem('dependency_version');
                    }
                    continue;
                }
                $file = null;
                $twin = null;
                if (!$first) {
                    // The library may be there already, even if its own catalog has no release for this server.
                    $name = $title ? $title((string) $key) : (string) $key;
                    $twin = $pin === null ? self::twin(['id' => (string) $key, 'title' => $name], $after) : null;
                }
                if ($twin === null) {
                    try {
                        $file = $resolve((string) $key, $pin, !$first);
                    } catch (Problem $e) {
                        throw $first || $e->data()['key'] === 'throttled' ? $e : new Problem('dependency_failed', ['name' => $name, 'reason' => $e->data()]);
                    }
                    if ($file['id'] !== (string) $key || ($pin !== null && $pin !== $file['version'])) {
                        throw new Problem('dependency_target');
                    }
                    $twin = !$first && $pin === null ? self::twin($file, $after) : null;
                }
                if ($twin !== null) {
                    // The library is already there from another catalog, and two copies would keep the server from starting.
                    foreach ($after as $name => $entry) {
                        if (array_key_exists($key, $entry['requires'])) {
                            unset($after[$name]['requires'][$key]);
                            $after[$name]['requires'] += [$twin => null];
                        }
                    }
                    continue;
                }
                $first = false;
                if (isset($before[$key]) && $before[$key]['version'] === $file['version']) {
                    throw new Problem('same_version');
                }
                $after[$key] = $file;
                if (count($after) > self::MAX_ENTRIES) {
                    throw new Problem('max_entries', ['count' => self::MAX_ENTRIES]);
                }
                foreach ($file['requires'] as $dependency => $required) {
                    $pending[] = [$dependency, $required];
                }
            }
        } elseif (isset($after[$id]) && in_array($action, ['enable', 'disable', 'remove'], true)) {
            if ($action === 'remove') {
                unset($after[$id]);
            } else {
                $after[$id]['enabled'] = $action === 'enable';
            }
        } else {
            throw new Problem('action');
        }

        if ($before === $after) {
            throw new Problem('no_change');
        }
        self::validate($after);

        return $after;
    }

    public static function validate(array $after): void
    {
        $visited = [];
        $visit = function ($key) use (&$visit, &$visited, $after) {
            if (isset($visited[$key])) {
                if (!$visited[$key]) {
                    throw new Problem('dependency_cycle');
                }
                return;
            }
            $visited[$key] = false;
            $file = $after[$key];
            foreach ($file['requires'] as $dep => $pin) {
                if (!isset($after[$dep]) || ($file['enabled'] && !$after[$dep]['enabled'])
                    || ($pin !== null && $after[$dep]['version'] !== $pin)) {
                    throw new Problem('dependency_missing');
                }
                $visit($dep);
            }
            foreach ($file['conflicts'] as $conflict) {
                if ($file['enabled'] && ($after[$conflict]['enabled'] ?? false)) {
                    throw new Problem('conflicting');
                }
            }
            $visited[$key] = true;
        };
        foreach ($after as $key => $file) {
            if ($file['enabled'] && self::twin($file, array_filter($after, fn ($other) => $other['enabled'])) !== null) {
                throw new Problem('twin', ['name' => $file['title']]);
            }
            $visit($key);
        }
        if (count($after) > self::MAX_ENTRIES || array_sum(array_column($after, 'size')) > self::MAX_TOTAL) {
            throw new Problem('max_total', ['count' => self::MAX_ENTRIES]);
        }
    }

    /** Names under which the same plugin or mod may be known elsewhere. */
    public static function names(array $file): array
    {
        return array_values(array_filter([$file['title'] ?? '', basename(rawurldecode($file['url'] ?? ''))]));
    }

    /** Key of the same plugin or mod from another catalog. */
    private static function twin(array $file, array $entries): string|int|null
    {
        foreach ($entries as $key => $entry) {
            if (self::source($key) !== self::source($file['id']) && Paper::duplicate(self::names($entry), self::names($file)) !== null) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Matches the managed files in the folder with entries that were installed at some point.
     * Needed after a restored backup or a file deleted by hand.
     *
     * @param  string[]  $names  File names in the folder
     * @param  array<int, array>  $known  Entries from earlier changes, newest first
     */
    public static function present(array $names, array $current, array $known): array
    {
        $found = [];
        foreach ([...array_values($current), ...$known] as $entry) {
            foreach ([true, false] as $enabled) {
                $entry['enabled'] = $enabled;
                if (!isset($found[$entry['id']]) && in_array(self::filename($entry), $names, true)) {
                    $found[$entry['id']] = $entry;
                }
            }
        }
        // Keep the known order, because plans compare the inventory including its order.
        $kept = array_intersect_key($current, $found);

        return array_replace($kept, $found);
    }

    public static function filename(array $file): string
    {
        return 'mm-'.$file['id'].'-'.$file['version'].'.jar'.($file['enabled'] ? '' : '.disabled');
    }
}
