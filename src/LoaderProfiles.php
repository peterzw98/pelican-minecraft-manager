<?php

namespace MinecraftManager;

use App\Models\{Egg, Server};
use DomainException;

final class LoaderProfiles
{
    public const MINECRAFT = '1.21.1';

    public static function kind(Server $server): ?string
    {
        $uuid = $server->egg->uuid;
        foreach (['fabric', 'forge'] as $loader) {
            if ($uuid === config("minecraft-manager.loader_eggs.$loader") && in_array('minecraft', $server->egg->tags ?? [], true)) {
                return $loader;
            }
        }

        return Paper::enabled(config('minecraft-manager.paper_eggs', []), $uuid, $server->egg->tags ?? []) ? 'paper' : null;
    }

    /** Folder the server loads its plugins or mods from. */
    public static function folder(Server $server): string
    {
        return self::kind($server) === 'paper' ? 'plugins' : 'mods';
    }

    public static function variables(Server $server): array
    {
        $vars = [];
        foreach ($server->variables as $var) {
            $vars[$var->env_variable] = $var->server_value ?? $var->default_value;
        }

        return $vars;
    }

    public static function version(Server $server): string
    {
        $vars = self::variables($server);
        return match (self::kind($server)) {
            'fabric' => $vars['LOADER_VERSION'] ?? '',
            'forge' => str_replace(self::MINECRAFT.'-', '', $vars['FORGE_VERSION'] ?? ''),
            default => '',
        };
    }

    public static function targets(): array
    {
        return array_filter([
            'paper' => config('minecraft-manager.paper_eggs', [])[0] ?? null,
            'fabric' => config('minecraft-manager.loader_eggs.fabric'),
            'forge' => config('minecraft-manager.loader_eggs.forge'),
        ]);
    }

    public static function target(string $kind): Egg
    {
        $uuid = self::targets()[$kind] ?? null;
        $egg = $uuid ? Egg::where('uuid', $uuid)->first() : null;
        if (!$egg || !in_array('minecraft', $egg->tags ?? [], true) || !isset($egg->docker_images['Java 21'])) {
            throw new DomainException('Das freigegebene Egg oder sein Java-21-Image fehlt.');
        }

        return $egg;
    }

    public static function verifyLoader(string $kind, string $version): void
    {
        if (!preg_match('/\A\d{1,3}\.\d{1,3}\.\d{1,3}\z/', $version)) {
            throw new DomainException('Bitte eine konkrete Loader-Version eingeben, etwa 0.16.14 oder 52.1.0.');
        }
        $request = \Illuminate\Support\Facades\Http::withoutRedirecting()->connectTimeout(3)->timeout(6)
            ->withUserAgent('Pelican-MinecraftManager/0.4.0');
        if ($kind === 'fabric') {
            $response = $request->get('https://meta.fabricmc.net/v2/versions/loader/'.self::MINECRAFT.'/'.$version);
            if ($response->ok() && $response->json('loader.version') === $version) {
                return;
            }
        } elseif ($kind === 'forge') {
            $build = self::MINECRAFT.'-'.$version;
            $response = $request->head("https://maven.minecraftforge.net/net/minecraftforge/forge/$build/forge-$build-installer.jar");
            if ($response->ok()) {
                return;
            }
        }
        throw new DomainException('Der gewählte Loader wurde für Minecraft 1.21.1 beim Hersteller nicht gefunden.');
    }

    public static function environment(Egg $egg, string $kind, ?string $loader = null): array
    {
        $defaults = $egg->variables->pluck('default_value', 'env_variable')->all();
        $settings = match ($kind) {
            'paper' => ['MINECRAFT_VERSION'=>self::MINECRAFT, 'PROJECT'=>'paper', 'USER_AGENT'=>'Pelican-MinecraftManager/0.4.0'],
            'fabric' => ['MC_VERSION'=>self::MINECRAFT, 'LOADER_VERSION'=>$loader ?? '0.16.14', 'FABRIC_VERSION'=>'1.1.0'],
            'forge' => ['MC_VERSION'=>self::MINECRAFT, 'FORGE_VERSION'=>self::MINECRAFT.'-'.($loader ?? '52.1.0')],
            default => throw new DomainException('Unbekanntes Profil.'),
        };
        if (array_diff_key($settings, $defaults)) {
            throw new DomainException('Die Variablen des Eggs passen nicht zum Profil.');
        }

        return $settings + $defaults;
    }
}
