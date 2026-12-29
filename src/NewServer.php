<?php

namespace MinecraftManager;

use App\Models\{Egg, Server, User};
use Illuminate\Support\Facades\DB;

/** What other plugins need to set up new Minecraft servers. Everything else in this plugin may change without notice. */
final class NewServer
{
    /** @return array<string, string> Software with an approved egg on this panel */
    public static function kinds(): array
    {
        $eggs = Egg::whereIn('uuid', array_merge(...array_values(config('minecraft-manager.eggs', []))) ?: [''])->pluck('uuid')->all();

        return array_filter(array_map(fn ($kind) => $kind['name'], LoaderProfiles::KINDS),
            fn ($name, $kind) => $name !== null && array_intersect(config("minecraft-manager.eggs.$kind", []), $eggs), ARRAY_FILTER_USE_BOTH);
    }

    public static function egg(string $kind): Egg
    {
        return LoaderProfiles::target($kind);
    }

    /** Software this egg installs, or null if its versions are unknown here. */
    public static function kind(Egg $egg): ?string
    {
        foreach (array_keys(self::kinds()) as $kind) {
            if (Paper::enabled(config("minecraft-manager.eggs.$kind", []), $egg->uuid, $egg->tags ?? [])) {
                return $kind;
            }
        }

        return null;
    }

    /** @return string[] Minecraft versions, newest first */
    public static function games(string $kind): array
    {
        $games = Versions::games($kind);
        // Right after a release of Minecraft some software only has previews, which are not installed here.
        while (LoaderProfiles::KINDS[$kind]['build'] && $games && !Versions::builds($kind, $games[0])) {
            array_shift($games);
        }

        return $games;
    }

    /** @return array{egg_id: int, image: string, startup: string, environment: array<string, string>} Without a build the newest one is used. */
    public static function settings(string $kind, string $game, ?string $build = null): array
    {
        $egg = LoaderProfiles::target($kind);
        if ($build === null && LoaderProfiles::KINDS[$kind]['build']) {
            $builds = in_array($game, Versions::games($kind), true) ? Versions::builds($kind, $game) : [];
            $build = $builds[0] ?? throw new Problem('software_game', ['name' => LoaderProfiles::KINDS[$kind]['name'], 'game' => $game]);
        }
        $build ??= '';
        Versions::check($kind, $game, $build);
        $java = Versions::java($game);

        return [
            'egg_id' => $egg->id,
            'image' => $egg->docker_images["Java $java"] ?? throw new Problem('java_image', ['game' => $game, 'java' => $java]),
            'startup' => array_values($egg->startup_commands)[0],
            'environment' => LoaderProfiles::environment($egg, $kind, $game, $build),
        ];
    }

    /** @return string[] Software with an approved egg that modpacks can be made for */
    private static function loaders(): array
    {
        return array_values(array_filter(array_keys(self::kinds()), fn ($kind) => isset(LoaderProfiles::KINDS[$kind]['pack'])));
    }

    /** @return array<string, array<string, mixed>> Modpacks with id, title, description, icon and downloads */
    public static function packs(string $query, bool $curseforge = false): array
    {
        $loaders = self::loaders();

        return $loaders ? app($curseforge ? CurseForge::class : Modrinth::class)->search(mb_substr($query, 0, 70), null, $loaders, 'modpack')['items'] : [];
    }

    public static function curseforge(): bool
    {
        return CurseForge::available();
    }

    /** @return array{title: string, number: string, kind: string, game: string, build: string, mods: int} Software the newest release of a modpack needs */
    public static function pack(string $reference): array
    {
        if (!Plan::validId($reference) || !self::loaders()) {
            throw new Problem('pack_other');
        }
        Download::$owner = 'new-server';
        $pack = LoaderPack::newest($reference, self::loaders());

        return array_intersect_key($pack, array_flip(['title', 'number', 'kind', 'game', 'build'])) + ['mods' => count(LoaderPack::mods($pack['files']))];
    }

    /** Starts installing a modpack on a server that was just set up and never started. */
    public static function install(Server $server, User $user, string $reference): void
    {
        $plan = LoaderPack::preview($server, $user, $reference);
        // Nothing can be lost yet, and the server may have no room for backups.
        Operations::submit($server, $user, $plan + ['first' => !Worlds::list($server) && !$plan['before'] && !$plan['loaderBefore']], false);
    }

    /** Another server now has the files of a server that no longer exists, so it also gets the list of installed mods. */
    public static function moved(string $from, string $to): void
    {
        DB::table('mm_operations')->where('server', $from)->whereNull('active')->update(['server' => $to]);
    }

    /** Whether this plugin is changing the files of a server. */
    public static function busy(Server $server): bool
    {
        return Operations::locked($server->uuid);
    }
}
