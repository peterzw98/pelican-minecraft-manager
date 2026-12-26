<?php

namespace MinecraftManager;

use DomainException;

final class Plan
{
    public static function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[a-zA-Z0-9]{8}\z/', $id) === 1;
    }

    public static function artifact(array $v, string $game): array
    {
        $id = $v['project_id'] ?? null;
        $version = $v['id'] ?? null;
        if (!self::validId($id) || !self::validId($version) || !Paper::release([$v], $id, $game)
            || !is_string($v['version_number'] ?? null) || !is_array($v['dependencies'] ?? null)) {
            throw new DomainException('Kein eindeutiges Paper-Release.');
        }
        $files = array_filter($v['files'], fn ($f) => ($f['primary'] ?? false) === true);
        $file = reset($files);
        $url = $file['url'] ?? '';
        if (count($files) !== 1 || !is_string($url)
            || !preg_match("~\Ahttps://cdn\.modrinth\.com/data/$id/versions/$version/[A-Za-z0-9_.+%-]+\.jar\z~D", $url)
            || preg_match('/%(?!20|2[Bb])/', $url)
            || !is_int($file['size'] ?? null) || $file['size'] < 1 || $file['size'] > 16777216
            || !preg_match('/\A[a-f0-9]{128}\z/', $file['hashes']['sha512'] ?? '')) {
            throw new DomainException('Dateiquelle, Größe oder SHA-512-Prüfsumme nicht freigegeben.');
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
            'number' => $v['version_number'], 'size' => $file['size'], 'hash' => $file['hashes']['sha512'],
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
                $first = false;
                $file = $resolve((string) $key, $pin);
                if ($file['id'] !== (string) $key || ($pin !== null && $pin !== $file['version'])) {
                    throw new DomainException('Abhängigkeit passt nicht zum Ziel.');
                }
                if (isset($before[$key]) && $before[$key]['version'] === $file['version']) {
                    throw new DomainException('Diese Version ist bereits vorhanden.');
                }
                $after[$key] = $file;
                if (count($after) > 8) {
                    throw new DomainException('Maximal acht Plugins in der Testversion.');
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
                    throw new DomainException('Inkompatible Plugins.');
                }
            }
            $visited[$key] = true;
        };
        foreach (array_keys($after) as $key) {
            $visit($key);
        }
        if (count($after) > 8 || array_sum(array_column($after, 'size')) > 33554432) {
            throw new DomainException('Maximal acht Plugins und 32 MiB Gesamtgröße.');
        }
    }

    public static function filename(array $file): string
    {
        return 'mm-'.$file['id'].'-'.$file['version'].'.jar'.($file['enabled'] ? '' : '.disabled');
    }
}
