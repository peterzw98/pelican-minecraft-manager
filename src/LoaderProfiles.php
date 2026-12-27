<?php

namespace MinecraftManager;

use App\Models\{Egg, Server};

/** What each server software calls its settings in the official Pelican eggs. */
final class LoaderProfiles
{
    public const KINDS = [
        'paper' => ['name' => 'Paper', 'game' => 'MINECRAFT_VERSION', 'build' => 'BUILD_NUMBER', 'folder' => 'plugins', 'catalog' => 'paper'],
        'purpur' => ['name' => 'Purpur', 'game' => 'MINECRAFT_VERSION', 'build' => 'BUILD_NUMBER', 'folder' => 'plugins', 'catalog' => 'paper'],
        // The egg compiles Spigot during every installation, so this plugin neither installs nor replaces it.
        'spigot' => ['name' => 'Spigot', 'game' => 'DL_VERSION', 'build' => null, 'folder' => 'plugins', 'catalog' => 'spigot', 'switch' => false],
        'vanilla' => ['name' => 'Vanilla', 'game' => 'VANILLA_VERSION', 'build' => null, 'folder' => null, 'catalog' => null],
        'fabric' => ['name' => 'Fabric', 'game' => 'MC_VERSION', 'build' => 'LOADER_VERSION', 'folder' => 'mods', 'catalog' => 'fabric', 'pack' => 'fabric-loader'],
        'quilt' => ['name' => 'Quilt', 'game' => 'MC_VERSION', 'build' => null, 'folder' => 'mods', 'catalog' => 'quilt', 'pack' => 'quilt-loader'],
        'forge' => ['name' => 'Forge', 'game' => 'MC_VERSION', 'build' => 'FORGE_VERSION', 'folder' => 'mods', 'catalog' => 'forge', 'pack' => 'forge'],
        'neoforge' => ['name' => 'NeoForge', 'game' => 'MC_VERSION', 'build' => 'NEOFORGE_VERSION', 'folder' => 'mods', 'catalog' => 'neoforge', 'pack' => 'neoforge'],
        // Other eggs, for example of FTB: they install and update the server themselves, so only the pages for every Minecraft server apply.
        'misc' => ['name' => null, 'game' => null, 'build' => null, 'folder' => null, 'catalog' => null, 'switch' => false],
    ];

    public static function kind(Server $server): ?string
    {
        foreach (array_keys(self::KINDS) as $kind) {
            if (Paper::enabled(config("minecraft-manager.eggs.$kind", []), $server->egg->uuid, $server->egg->tags ?? [])) {
                return $kind;
            }
        }

        return null;
    }

    public static function name(Server $server): string
    {
        return self::KINDS[self::kind($server)]['name'] ?? $server->egg->name;
    }

    /** Folder the server loads its plugins or mods from. */
    public static function folder(Server $server): ?string
    {
        return self::KINDS[self::kind($server)]['folder'] ?? null;
    }

    /** Loader name used by Modrinth. */
    public static function catalog(Server $server): ?string
    {
        return self::KINDS[self::kind($server)]['catalog'] ?? null;
    }

    /** @return string[] Labels a release may carry to run on this loader. */
    public static function labels(string $catalog): array
    {
        return $catalog === 'spigot' ? ['spigot', 'bukkit'] : [$catalog];
    }

    /** Whether the catalog offers plugins instead of mods. */
    public static function plugins(string $catalog): bool
    {
        return in_array($catalog, ['paper', 'spigot'], true);
    }

    public static function switchable(?string $kind): bool
    {
        return isset(self::KINDS[$kind]) && (self::KINDS[$kind]['switch'] ?? true);
    }

    /** @return string[] Software whose modpacks this server can get. A server that cannot load mods is changed to the software of the pack. */
    public static function packs(Server $server): array
    {
        $kind = self::kind($server);
        if (isset(self::KINDS[$kind]['pack'])) {
            return [$kind];
        }

        return self::switchable($kind) ? array_values(array_filter(array_keys(self::targets()), fn ($target) => isset(self::KINDS[$target]['pack']))) : [];
    }

    public static function variables(Server $server): array
    {
        $vars = [];
        foreach ($server->variables as $var) {
            $vars[$var->env_variable] = $var->server_value ?? $var->default_value ?? '';
        }

        return $vars;
    }

    public static function valid(mixed $game): bool
    {
        return is_string($game) && preg_match('/\A\d{1,2}\.\d{1,2}(?:\.\d{1,2})?\z/', $game) === 1;
    }

    /** Fixed Minecraft version, or null for floating values such as "latest". */
    public static function game(Server $server): ?string
    {
        $kind = self::kind($server);
        $vars = self::variables($server);
        $build = trim($vars['FORGE_VERSION'] ?? $vars['NEOFORGE_VERSION'] ?? '');
        $game = match (true) {
            $kind === null, $kind === 'paper' && ($vars['PROJECT'] ?? null) !== 'paper' => null,
            // The install scripts prefer a fixed loader build over the Minecraft version.
            $kind === 'forge' && $build !== '' => explode('-', $build)[0],
            $kind === 'neoforge' && $build !== '' => Versions::neoforgeGame($build),
            default => trim($vars[self::KINDS[$kind]['game'] ?? ''] ?? ''),
        };

        return self::valid($game) ? $game : null;
    }

    /** Installed build or loader version, empty if it is not fixed. */
    public static function version(Server $server): string
    {
        $variable = self::KINDS[self::kind($server)]['build'] ?? null;
        $build = $variable ? trim(self::variables($server)[$variable] ?? '') : '';
        if (self::kind($server) === 'forge') {
            $build = preg_replace('/\A[\d.]+-/', '', $build);
        }

        return preg_match('/\A\d[\d.]*\z/', $build) ? $build : '';
    }

    /** @return array<string, string> Software with an approved egg on this panel that a server can be changed to. */
    public static function targets(): array
    {
        return array_map(fn ($kind) => $kind['name'], array_filter(self::KINDS, fn ($kind) => self::switchable($kind) && (bool) config("minecraft-manager.eggs.$kind", []), ARRAY_FILTER_USE_KEY));
    }

    public static function target(string $kind): Egg
    {
        $egg = Egg::whereIn('uuid', config("minecraft-manager.eggs.$kind", []))->first();
        if (!$egg || !in_array('minecraft', $egg->tags ?? [], true)) {
            throw new Problem('egg_missing');
        }

        return $egg;
    }

    /** @param array<string, string> $current Values to keep if the egg stays the same. */
    public static function environment(Egg $egg, string $kind, string $game, string $build, array $current = []): array
    {
        $defaults = array_map(strval(...), $egg->variables->pluck('default_value', 'env_variable')->all());
        $settings = [self::KINDS[$kind]['game'] => $game];
        if ($variable = self::KINDS[$kind]['build']) {
            $settings[$variable] = $kind === 'forge' ? "$game-$build" : $build;
        }
        if ($kind === 'paper') {
            $settings += ['PROJECT' => 'paper', 'USER_AGENT' => Modrinth::AGENT];
        } elseif ($kind === 'fabric') {
            $settings['FABRIC_VERSION'] = '1.1.0';
        }
        if (array_diff_key($settings, $defaults)) {
            throw new Problem('egg_variables');
        }
        // A custom download address would silently override the selected version.
        if (isset($defaults['DL_PATH'])) {
            $settings['DL_PATH'] = '';
        }

        return $settings + array_intersect_key($current, $defaults) + $defaults;
    }
}
