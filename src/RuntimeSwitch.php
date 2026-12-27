<?php

namespace MinecraftManager;

use App\Enums\ServerState;
use App\Models\{Egg, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Servers\{ReinstallServerService, StartupModificationService};
use RuntimeException;

/** Changes the server software, its build or the Minecraft version through the install script of the egg. */
final class RuntimeSwitch
{
    /** Folders with what a server had before a modpack changed its software. */
    public const ASIDE = '/\Aold-[a-z]+-\d{8}-\d{6}\z/';

    public static function preview(Server $server, User $user, string $kind, string $game, string $build): array
    {
        $plan = Operations::basePlan($server, $user, 'software');
        if (Operations::loaderPack($server->uuid)) {
            throw new Problem('pack_version');
        }
        $build = isset(LoaderProfiles::KINDS[$kind]['build']) ? $build : '';
        if ($kind === LoaderProfiles::kind($server) && $game === $plan['game'] && $build === LoaderProfiles::version($server)) {
            throw new Problem('same_software');
        }
        $runtime = self::runtime($server, $kind, $game, $build);
        $before = Operations::inventory($server->uuid);
        $after = $game === $plan['game'] || !$before ? $before : Operations::migrate($before, $game, $kind);
        Java::check($after, $runtime['image'], LoaderProfiles::KINDS[$kind]['catalog'] ?? '', true);

        return $plan + compact('before', 'after', 'runtime') + ['loaderBefore' => null, 'loaderAfter' => null, 'previous' => self::snapshot($server)];
    }

    /** Minecraft version of the newest world, or null if there is none. */
    public static function world(Server $server, ?string $game): ?string
    {
        $newest = null;
        foreach (Worlds::list($server) as $world) {
            $version = LoaderProfiles::valid($world['version']) ? $world['version'] : $game;
            if ($version === null) {
                throw new Problem('world_unknown', ['world' => $world['folder']]);
            }
            $newest = $newest === null || version_compare($version, $newest, '>') ? $version : $newest;
        }

        return $newest;
    }

    /** @param  bool  $fresh  Old worlds, plugins and mods are set aside, so they do not have to fit the new software */
    public static function runtime(Server $server, string $kind, string $game, string $build, bool $fresh = false): array
    {
        if (!isset(LoaderProfiles::KINDS[$kind])) {
            throw new Problem('software_unknown');
        }
        $current = LoaderProfiles::kind($server);
        $old = LoaderProfiles::game($server);
        // A failed change would have to compile Spigot again, which can take long and fail itself.
        if (!LoaderProfiles::switchable($kind) || !LoaderProfiles::switchable($current)) {
            throw new Problem('software_spigot');
        }
        // A failed change installs the current software again.
        if ($current === 'purpur' && $old !== null && Versions::ambiguous($old)) {
            throw new Problem('software_return', ['game' => $old]);
        }
        Versions::check($kind, $game, $build);
        $world = $fresh ? null : self::world($server, LoaderProfiles::game($server));
        $related = self::related($kind, $current);
        if ($world !== null && !$related) {
            throw new Problem('world_transfer', ['old' => LoaderProfiles::KINDS[$current]['name'], 'new' => LoaderProfiles::KINDS[$kind]['name']]);
        }
        if ($world !== null && version_compare($game, $world, '<')) {
            throw new Problem('world_newer', ['world' => $world, 'game' => $game]);
        }
        if (!$related && !$fresh) {
            self::requireEmpty($server);
        }
        $egg = LoaderProfiles::target($kind);
        $environment = LoaderProfiles::environment($egg, $kind, $game, $build, $egg->id === $server->egg_id ? LoaderProfiles::variables($server) : []);
        // These eggs ignore the variable and always write server.jar.
        foreach ([$kind => $environment, $current => LoaderProfiles::variables($server)] as $software => $variables) {
            if (in_array($software, ['fabric', 'quilt'], true) && ($variables['SERVER_JARFILE'] ?? 'server.jar') !== 'server.jar') {
                throw new Problem('software_jar');
            }
        }
        $java = Versions::java($game);
        $same = $egg->id === $server->egg_id;
        $image = $same && $game === LoaderProfiles::game($server) ? $server->image : ($egg->docker_images["Java $java"] ?? null);
        if (!$image) {
            throw new Problem('java_image', ['game' => $game, 'java' => $java]);
        }

        return compact('kind', 'game', 'build', 'image') + [
            'egg' => $egg->uuid, 'revision' => self::revision($egg),
            'startup' => $same ? $server->startup : array_values($egg->startup_commands)[0],
        ] + compact('environment');
    }

    /** Everything needed to install the current software again. */
    public static function snapshot(Server $server): array
    {
        return ['kind' => LoaderProfiles::kind($server), 'game' => LoaderProfiles::game($server), 'build' => LoaderProfiles::version($server),
            'egg' => $server->egg->uuid, 'revision' => self::revision($server->egg), 'image' => $server->image,
            'startup' => $server->startup, 'environment' => LoaderProfiles::variables($server)];
    }

    private static function revision(Egg $egg): string
    {
        return hash('sha256', serialize([$egg->uuid, $egg->updated_at?->timestamp, $egg->startup_commands, $egg->docker_images]));
    }

    /** Another kind of software cannot use the old plugins, mods and settings. */
    private static function requireEmpty(Server $server): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        foreach ($fs->getDirectory('/') as $entry) {
            self::rejectLink($entry);
            if (!($entry['directory'] ?? false)) {
                continue;
            }
            // The Quilt egg leaves an empty folder of this name behind.
            if ($entry['name'] === 'server' && array_diff(array_column($fs->getDirectory('/server'), 'name'), Worlds::OTHER) === []) {
                continue;
            }
            if (!in_array($entry['name'], Worlds::OTHER, true) && !preg_match(self::ASIDE, $entry['name'])) {
                throw new Problem('folder_unknown', ['folder' => $entry['name']]);
            }
            if (in_array($entry['name'], ['mods', 'plugins'], true) && $fs->getDirectory('/'.$entry['name'])) {
                throw new Problem('folder_filled', ['folder' => $entry['name']]);
            }
        }
    }

    /**
     * What a pack for another kind of software cannot use: plugins, mods, worlds and every unknown folder, which may hold worlds too.
     *
     * @return string[]
     */
    public static function leftovers(Server $server): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $root = $fs->getDirectory('/');
        $worlds = [explode('/', Worlds::active($fs, array_column($root, 'name')))[0], ...array_column(Worlds::list($server), 'folder')];
        $folders = [];
        foreach ($root as $entry) {
            self::rejectLink($entry);
            $name = $entry['name'];
            $known = str_starts_with($name, '.') || preg_match(self::ASIDE, $name) || in_array($name, array_diff(Worlds::OTHER, ['plugins', 'mods']), true);
            if (($entry['directory'] ?? false) && (!$known || in_array($name, $worlds, true))) {
                $folders[] = $name;
            }
        }
        sort($folders);

        return $folders;
    }

    /** Wings does not tell whether a link leads to a folder, which may be a world. */
    private static function rejectLink(array $entry): void
    {
        if (($entry['symlink'] ?? false) && !in_array($entry['name'], array_diff(Worlds::OTHER, ['plugins', 'mods']), true)) {
            throw new Problem('folder_link', ['name' => $entry['name']]);
        }
    }

    /** @return string[] Folders that are set aside at the moment, which may be none or only some of them */
    public static function moved(Server $server, array $aside): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);

        return in_array($aside['folder'], array_column($fs->getDirectory('/'), 'name'), true)
            ? array_values(array_intersect($aside['folders'], array_column($fs->getDirectory('/'.$aside['folder']), 'name'))) : [];
    }

    /** @param  array{folder: string, folders: string[]}  $aside */
    public static function setAside(Server $server, array $aside): void
    {
        if ($aside['folders']) {
            $fs = app(DaemonFileRepository::class)->setServer($server);
            $fs->createDirectory($aside['folder'], '/')->throw();
            $fs->renameFiles('/', array_map(fn ($folder) => ['from' => $folder, 'to' => "$aside[folder]/$folder"], $aside['folders']))->throw();
        }
    }

    /** Moves everything back. Continues where an earlier attempt stopped. */
    public static function takeBack(Server $server, array $aside): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $root = array_column($fs->getDirectory('/'), 'name');
        if (!in_array($aside['folder'], $root, true)) {
            return;
        }
        $moved = self::moved($server, $aside);
        // The pack leaves an empty folder "mods" behind.
        $new = array_values(array_intersect($moved, $root));
        foreach ($new as $folder) {
            if ($fs->getDirectory('/'.$folder)) {
                throw new Problem('aside_return', ['folder' => $folder, 'aside' => $aside['folder']]);
            }
        }
        if ($new) {
            $fs->deleteFiles('/', $new)->throw();
        }
        if ($moved) {
            $fs->renameFiles('/', array_map(fn ($folder) => ['from' => "$aside[folder]/$folder", 'to' => $folder], $moved))->throw();
        }
        if (!$fs->getDirectory('/'.$aside['folder'])) {
            $fs->deleteFiles('/', [$aside['folder']])->throw();
        }
    }

    private static function related(string $kind, ?string $current): bool
    {
        return $kind === $current || !array_diff([$kind, $current], ['paper', 'purpur']);
    }

    public static function begin(Server $server, array $runtime): void
    {
        $egg = Egg::where('uuid', $runtime['egg'])->firstOrFail();
        if (self::revision($egg) !== $runtime['revision']) {
            throw new RuntimeException('Egg changed');
        }
        $other = !self::related($runtime['kind'], LoaderProfiles::kind($server));
        $quilt = !$other && $runtime['kind'] === 'quilt';
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $root = array_column($fs->getDirectory('/'), 'name');
        // An old start file would make a failed installation look complete.
        // Libraries of another loader make some install scripts fail without an error message.
        // The Quilt script cannot even replace its own, and leaves the new ones in the folder "server".
        $old = array_intersect([$runtime['environment']['SERVER_JARFILE'] ?? 'server.jar', 'unix_args.txt',
            ...($other ? ['libraries', 'versions', 'server'] : []), ...($quilt ? ['libraries'] : [])], $root);
        if ($quilt && in_array('server', $root, true) && collect($fs->getDirectory('/server'))->contains('name', 'libraries')) {
            $old[] = 'server/libraries';
        }
        if ($old) {
            $fs->deleteFiles('/', array_values($old))->throw();
        }
        $server = app(StartupModificationService::class)->setUserLevel(User::USER_LEVEL_ADMIN)->handle($server, [
            'egg_id' => $egg->id, 'environment' => $runtime['environment'], 'docker_image' => $runtime['image'],
            'startup' => $runtime['startup'], 'skip_scripts' => false,
        ]);
        app(ReinstallServerService::class)->handle($server);
    }

    public static function finished(Server $server, array $runtime): bool
    {
        if ($server->status === ServerState::Installing) {
            return false;
        }
        $files = array_column(app(DaemonFileRepository::class)->setServer($server)->getDirectory('/'), 'mime', 'name');
        $jar = $runtime['environment']['SERVER_JARFILE'] ?? 'server.jar';
        // Since Minecraft 26 the egg turns the start file of Forge into the server jar again.
        $modern = version_compare($runtime['game'] ?? '99', '1.17', '>=') && version_compare($runtime['game'] ?? '1.99', '2', '<');
        $expected = match (true) {
            $runtime['kind'] === 'neoforge', $runtime['kind'] === 'forge' && $modern => ['unix_args.txt', 'libraries'],
            $runtime['kind'] === 'quilt' => [$jar, 'libraries'],
            default => [$jar],
        };
        // The scripts of some eggs report success even if a download failed and only an error message was saved.
        if ($server->status !== null || array_diff($expected, array_keys($files))
            || (in_array($jar, $expected, true) && !preg_match('~java-archive|zip~', $files[$jar] ?? ''))) {
            throw new RuntimeException('Installation failed');
        }

        return true;
    }
}
