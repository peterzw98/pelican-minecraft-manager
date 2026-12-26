<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Servers\{ReinstallServerService, StartupModificationService};
use App\Models\User;
use DomainException;
use RuntimeException;

final class RuntimeSwitch
{
    public static function preview(Server $server, User $user, string $target, ?string $loader = null): array
    {
        if ($server->uuid !== config('minecraft-manager.loader_server')) {
            throw new DomainException('Softwarewechsel nur auf dem dafür eingerichteten Testserver.');
        }
        $plan = Operations::basePlan($server, $user, 'software');
        if ($plan['game'] !== LoaderProfiles::MINECRAFT || (LoaderProfiles::kind($server) === $target && (!$loader || $loader === LoaderProfiles::version($server)))
            || Operations::installedPack($server->uuid) || Operations::loaderPack($server->uuid)) {
            throw new DomainException('Wechsel nur bei Minecraft 1.21.1 und ohne installiertes Pack verfügbar.');
        }
        $egg = LoaderProfiles::target($target);
        if ($loader !== null && $target !== 'paper') {
            LoaderProfiles::verifyLoader($target, $loader);
        }
        LoaderProfiles::environment($egg, $target, $loader);
        self::checkFiles($server);
        $before = $after = Operations::inventory($server->uuid);

        return $plan + compact('before', 'after', 'target', 'loader') + ['eggRevision'=>self::revision($egg)];
    }

    private static function revision(\App\Models\Egg $egg): string
    {
        return hash('sha256', serialize([$egg->uuid, $egg->updated_at, $egg->startup_commands, $egg->docker_images]));
    }

    public static function checkFiles(Server $server): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        foreach ($fs->getDirectory('/') as $entry) {
            if (($entry['directory'] ?? false) && !in_array($entry['name'], ['libraries', 'versions', 'plugins', 'mods', 'config', 'defaultconfigs'], true)) {
                throw new DomainException('Unbekanntes Verzeichnis im Serverstamm. Ein Softwarewechsel könnte Weltdaten betreffen.');
            }
            if (($entry['symlink'] ?? false) && $entry['name'] !== 'unix_args.txt') {
                throw new DomainException('Unerwarteter symbolischer Link im Serverstamm.');
            }
            if ($entry['name'] === 'level.dat' || $entry['name'] === 'eula.txt') {
                throw new DomainException('Dieses Laborprofil wechselt nur ungestartete Server.');
            }
        }
        foreach ($fs->getDirectory('/') as $entry) {
            if (($entry['directory'] ?? false) && in_array($entry['name'], ['mods', 'plugins', 'config', 'defaultconfigs'], true)
                && $fs->getDirectory('/'.$entry['name'])) {
                throw new DomainException('Vor einem Softwarewechsel müssen Mods, Plugins und Pack-Konfigurationen entfernt werden.');
            }
        }
    }

    public static function apply(Server $server, array $plan): void
    {
        $egg = LoaderProfiles::target($plan['target']);
        if (self::revision($egg) !== $plan['eggRevision']) {
            throw new RuntimeException('Egg changed');
        }
        self::checkFiles($server);
        $server = app(StartupModificationService::class)->setUserLevel(User::USER_LEVEL_ADMIN)->handle($server, [
            'egg_id'=>$egg->id, 'environment'=>LoaderProfiles::environment($egg, $plan['target'], $plan['loader'] ?? null),
            'docker_image'=>$egg->docker_images['Java 21'], 'skip_scripts'=>false,
        ]);
        app(ReinstallServerService::class)->handle($server);
        for ($i = 0; $i < 300; $i++) {
            sleep(1);
            $state = $server->refresh()->status;
            if ($state === null) {
                $fs = app(DaemonFileRepository::class)->setServer($server);
                $names = array_column($fs->getDirectory('/'), 'name');
                $expected = match ($plan['target']) {
                    'forge' => ['unix_args.txt', 'libraries'],
                    'fabric' => ['server.jar', 'minecraft-server.jar', 'fabric-server-launcher.properties'],
                    default => ['server.jar'],
                };
                if (array_diff($expected, $names)) {
                    throw new RuntimeException('Installer output missing');
                }
                return;
            }
            if ($state !== \App\Enums\ServerState::Installing) {
                break;
            }
        }
        throw new RuntimeException('Installer failed or timed out');
    }
}
