<?php

namespace MinecraftManager;

use App\Enums\ServerState;
use App\Models\{Egg, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Servers\{ReinstallServerService, StartupModificationService};
use DomainException;
use RuntimeException;

/** Changes the server software, its build or the Minecraft version through the install script of the egg. */
final class RuntimeSwitch
{
    public static function preview(Server $server, User $user, string $kind, string $game, string $build): array
    {
        $plan = Operations::basePlan($server, $user, 'software');
        if (Operations::loaderPack($server->uuid)) {
            throw new DomainException('Das installierte Modpack gibt die Version vor. Aktualisiere oder entferne es unter Modpacks.');
        }
        $build = isset(LoaderProfiles::KINDS[$kind]['build']) ? $build : '';
        if ($kind === LoaderProfiles::kind($server) && $game === $plan['game'] && $build === LoaderProfiles::version($server)) {
            throw new DomainException('Diese Version ist bereits installiert.');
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
                throw new DomainException('Die Minecraft-Version der Welt '.$world['folder'].' ist nicht erkennbar. Trage zuerst unter Startup eine feste Version ein.');
            }
            $newest = $newest === null || version_compare($version, $newest, '>') ? $version : $newest;
        }

        return $newest;
    }

    public static function runtime(Server $server, string $kind, string $game, string $build): array
    {
        if (!isset(LoaderProfiles::KINDS[$kind])) {
            throw new DomainException('Unbekannte Software.');
        }
        Versions::check($kind, $game, $build);
        $current = LoaderProfiles::kind($server);
        $world = self::world($server, LoaderProfiles::game($server));
        $related = self::related($kind, $current);
        if ($world !== null && !$related) {
            throw new DomainException('Dieser Server hat schon eine Welt. Zwischen '.LoaderProfiles::KINDS[$current]['name'].' und '.LoaderProfiles::KINDS[$kind]['name'].' lässt sie sich nicht sicher übernehmen.');
        }
        if ($world !== null && version_compare($game, $world, '<')) {
            throw new DomainException("Die Welt wurde mit Minecraft $world gespeichert und lässt sich nicht mit $game öffnen.");
        }
        if (!$related) {
            self::requireEmpty($server);
        }
        $egg = LoaderProfiles::target($kind);
        $java = Versions::java($game);
        $same = $egg->id === $server->egg_id;
        $image = $same && $game === LoaderProfiles::game($server) ? $server->image : ($egg->docker_images["Java $java"] ?? null);
        if (!$image) {
            throw new DomainException("Minecraft $game braucht Java $java. Das freigegebene Egg bietet dieses Image nicht an.");
        }

        return compact('kind', 'game', 'build', 'image') + [
            'egg' => $egg->uuid, 'revision' => self::revision($egg),
            'startup' => $same ? $server->startup : array_values($egg->startup_commands)[0],
            'environment' => LoaderProfiles::environment($egg, $kind, $game, $build, $same ? LoaderProfiles::variables($server) : []),
        ];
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
            if (!($entry['directory'] ?? false)) {
                continue;
            }
            // The Quilt egg leaves an empty folder of this name behind.
            if ($entry['name'] === 'server' && array_diff(array_column($fs->getDirectory('/server'), 'name'), Worlds::OTHER) === []) {
                continue;
            }
            if (!in_array($entry['name'], Worlds::OTHER, true)) {
                throw new DomainException("Der Ordner {$entry['name']} ist unbekannt und könnte Weltdaten enthalten. Verschiebe oder lösche ihn zuerst.");
            }
            if (in_array($entry['name'], ['mods', 'plugins'], true) && $fs->getDirectory('/'.$entry['name'])) {
                throw new DomainException("Der Ordner {$entry['name']} ist nicht leer. Entferne zuerst alle Plugins oder Mods.");
            }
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
        if (!self::related($runtime['kind'], LoaderProfiles::kind($server))) {
            // Libraries of another loader make some install scripts fail without an error message.
            $fs = app(DaemonFileRepository::class)->setServer($server);
            $old = array_intersect(['libraries', 'versions', 'server', 'unix_args.txt'], array_column($fs->getDirectory('/'), 'name'));
            if ($old) {
                $fs->deleteFiles('/', array_values($old))->throw();
            }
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
        $modern = version_compare($runtime['game'] ?? '99', '1.17', '>=');
        $expected = match (true) {
            $runtime['kind'] === 'neoforge', $runtime['kind'] === 'forge' && $modern => ['unix_args.txt', 'libraries'],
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
