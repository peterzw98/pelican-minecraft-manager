<?php

namespace MinecraftManager;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Throwable;

final class Worlds
{
    /** Folders the server software creates that never contain a world. */
    public const OTHER = ['libraries', 'versions', 'plugins', 'mods', 'config', 'defaultconfigs', 'logs', 'crash-reports', 'cache', 'debug',
        '.cache', '.fabric', '.mixin.out', '.quilt', 'kubejs', 'resourcepacks', 'shaderpacks', 'datapacks'];

    /** @return array<int, array{folder: string, name: ?string, version: ?string, played: ?int, hardcore: bool, difficulty: ?int, seed: ?string}> */
    public static function list(Server $server): array
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $worlds = [];
        foreach ($fs->getDirectory('/') as $entry) {
            if (!($entry['directory'] ?? false) || ($entry['symlink'] ?? false) || in_array($entry['name'], self::OTHER, true)) {
                continue;
            }
            if (collect($fs->getDirectory('/'.$entry['name']))->contains('name', 'level.dat')) {
                $worlds[] = self::details($fs, $entry['name']);
            }
        }

        return $worlds;
    }

    private static function details(DaemonFileRepository $fs, string $folder): array
    {
        try {
            $data = Nbt::read($fs->getContent("/$folder/level.dat", 4194304))['Data'] ?? [];
        } catch (Throwable) {
            $data = [];
        }
        $seed = $data['WorldGenSettings']['seed'] ?? $data['RandomSeed'] ?? null;
        $difficulty = $data['Difficulty'] ?? $data['difficulty_settings']['difficulty'] ?? null;

        return [
            'folder' => $folder, 'name' => is_string($data['LevelName'] ?? null) ? $data['LevelName'] : null,
            'version' => is_string($data['Version']['Name'] ?? null) ? $data['Version']['Name'] : null,
            'played' => is_int($data['LastPlayed'] ?? null) ? intdiv($data['LastPlayed'], 1000) : null,
            'hardcore' => (bool) ($data['hardcore'] ?? $data['difficulty_settings']['hardcore'] ?? false),
            'difficulty' => is_string($difficulty) ? array_search($difficulty, ['peaceful', 'easy', 'normal', 'hard'], true) : $difficulty,
            'seed' => is_int($seed) ? (string) $seed : null,
        ];
    }
}
