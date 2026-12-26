<?php

namespace MinecraftManager;

use DomainException;

final class Plan
{
    public const MAX_FILE = 536870912;
    public const MAX_TOTAL = 2147483648;
    private const MAX_ENTRIES = 100;

    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A(?:[a-zA-Z0-9]{8}|cf-[1-9]\d{0,9})\z/', $id) === 1;
    }

    public static function artifact(array $v, string $game, string $loader = 'paper'): array
    {
        $id = $v['project_id'] ?? null;
        $version = $v['id'] ?? null;
        if (!self::validId($id) || !self::validId($version) || !Paper::release([$v], $id, $game, $loader)
            || !is_string($v['version_number'] ?? null) || !is_array($v['dependencies'] ?? null)) {
            throw new DomainException('Kein passendes stabiles Release für diese Minecraft-Version und Software.');
        }
        $files = array_filter($v['files'], fn ($f) => ($f['primary'] ?? false) === true);
        $file = reset($files);
        $url = $file['url'] ?? '';
        // CurseForge publishes nothing stronger than SHA-1.
        [$address, $hash] = CurseForge::owns($id)
            ? [CurseForge::address('jar'), preg_match('/\A[a-f0-9]{40}\z/', $file['hashes']['sha1'] ?? '') ? $file['hashes']['sha1'] : null]
            : ["~\Ahttps://cdn\.modrinth\.com/data/$id/versions/[^/?#\\\\\s]+/[^/?#\\\\\s]+\.jar\z~D", preg_match('/\A[a-f0-9]{128}\z/', $file['hashes']['sha512'] ?? '') ? $file['hashes']['sha512'] : null];
        if (count($files) !== 1 || !is_string($url)
            || !preg_match($address, $url)
            || !is_int($file['size'] ?? null) || $file['size'] < 1 || $file['size'] > self::MAX_FILE || $hash === null) {
            throw new DomainException('Dateiquelle, Größe oder Prüfsumme nicht freigegeben.');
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
                throw new DomainException('Abhängigkeit ohne eindeutiges Projekt.');
            }
            if ($type === 'incompatible') {
                $conflicts[] = $target;
            } elseif ($type === 'required' && !array_key_exists($target, $requires)) {
                $requires[$target] = $pin;
            } else {
                throw new DomainException('Unklare Abhängigkeit.');
            }
        }

        return compact('id', 'version', 'url', 'requires', 'conflicts') + [
            'number' => $v['version_number'], 'size' => $file['size'], 'hash' => $hash,
            'enabled' => true,
        ];
    }

    public static function change(array $before, string $action, string $id, callable $resolve): array
    {
        if (!self::validId($id)) {
            throw new DomainException('Unbekanntes Projekt.');
        }
        $after = $before;
        if ($action === 'install') {
            $pending = [[$id, null]];
            $first = true;
            while ($pending) {
                [$key, $pin] = array_pop($pending);
                if (!$first && isset($after[$key])) {
                    if ($pin !== null && $after[$key]['version'] !== $pin) {
                        throw new DomainException('Abweichende Version einer vorhandenen Bibliothek.');
                    }
                    continue;
                }
                $file = $resolve((string) $key, $pin);
                if ($file['id'] !== (string) $key || ($pin !== null && $pin !== $file['version'])) {
                    throw new DomainException('Abhängigkeit passt nicht zum Ziel.');
                }
                if (!$first && $pin === null && ($twin = self::twin($file, $after)) !== null) {
                    // The library is already there from the other catalog, and two copies would keep the server from starting.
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
                    throw new DomainException('Diese Version ist bereits vorhanden.');
                }
                $after[$key] = $file;
                if (count($after) > self::MAX_ENTRIES) {
                    throw new DomainException('Es lassen sich höchstens '.self::MAX_ENTRIES.' Plugins oder Mods verwalten.');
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
            throw new DomainException('Aktion nicht verfügbar.');
        }

        if ($before === $after) {
            throw new DomainException('Keine Änderung.');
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
                    throw new DomainException('Zyklische Abhängigkeit.');
                }
                return;
            }
            $visited[$key] = false;
            $file = $after[$key];
            foreach ($file['requires'] as $dep => $pin) {
                if (!isset($after[$dep]) || ($file['enabled'] && !$after[$dep]['enabled'])
                    || ($pin !== null && $after[$dep]['version'] !== $pin)) {
                    throw new DomainException('Eine benötigte Bibliothek fehlt oder würde deaktiviert.');
                }
                $visit($dep);
            }
            foreach ($file['conflicts'] as $conflict) {
                if ($file['enabled'] && ($after[$conflict]['enabled'] ?? false)) {
                    throw new DomainException('Diese Plugins oder Mods sind nicht miteinander kompatibel.');
                }
            }
            $visited[$key] = true;
        };
        foreach ($after as $key => $file) {
            if ($file['enabled'] && self::twin($file, array_filter($after, fn ($other) => $other['enabled'])) !== null) {
                throw new DomainException("{$file['title']} ist schon aus dem anderen Katalog installiert. Entferne den Eintrag zuerst.");
            }
            $visit($key);
        }
        if (count($after) > self::MAX_ENTRIES || array_sum(array_column($after, 'size')) > self::MAX_TOTAL) {
            throw new DomainException('Es lassen sich höchstens '.self::MAX_ENTRIES.' Plugins oder Mods mit zusammen 2 GiB verwalten.');
        }
    }

    /** Names under which the same plugin or mod may be known elsewhere. */
    public static function names(array $file): array
    {
        return array_values(array_filter([$file['title'] ?? '', basename(rawurldecode($file['url'] ?? ''))]));
    }

    /** Key of the same plugin or mod from the other catalog. */
    private static function twin(array $file, array $entries): string|int|null
    {
        foreach ($entries as $key => $entry) {
            if (CurseForge::owns($key) !== CurseForge::owns($file['id']) && Paper::duplicate(self::names($entry), self::names($file)) !== null) {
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
