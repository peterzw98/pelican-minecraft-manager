<?php

namespace MinecraftManager;

use App\Models\{Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Http\Client\{ConnectionException, RequestException};
use Throwable;

final class Worlds
{
    /** Folders the server software creates that never contain a world. */
    public const OTHER = ['libraries', 'versions', 'plugins', 'mods', 'config', 'defaultconfigs', 'logs', 'crash-reports', 'cache', 'debug',
        '.cache', '.fabric', '.mixin.out', '.quilt', 'kubejs', 'resourcepacks', 'shaderpacks', 'datapacks'];

    private const ARCHIVE = 'mm-import.zip';

    /** Paper keeps the Nether and the End in folders next to the world. */
    private const DIMENSIONS = ['', '_nether', '_the_end'];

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
        $difficulty = is_string($difficulty) ? array_search($difficulty, ['peaceful', 'easy', 'normal', 'hard'], true) : $difficulty;
        $played = is_int($data['LastPlayed'] ?? null) ? intdiv($data['LastPlayed'], 1000) : 0;

        return [
            'folder' => $folder, 'name' => is_string($data['LevelName'] ?? null) ? $data['LevelName'] : null,
            'version' => is_string($data['Version']['Name'] ?? null) ? $data['Version']['Name'] : null,
            'played' => $played > 0 && $played < time() + 86400 ? $played : null,
            'hardcore' => (bool) ($data['hardcore'] ?? $data['difficulty_settings']['hardcore'] ?? false),
            'difficulty' => is_int($difficulty) ? $difficulty : null,
            'seed' => is_int($seed) ? (string) $seed : null,
        ];
    }

    /** Folder of the world the server loads. */
    public static function active(DaemonFileRepository $fs, array $root): string
    {
        $name = in_array('server.properties', $root, true)
            ? Properties::parse($fs->getContent('/server.properties', 262144))['level-name'] ?? '' : '';

        return $name === '' ? 'world' : $name;
    }

    private static function activate(DaemonFileRepository $fs, string $folder): void
    {
        $fs->putContent('/server.properties', Properties::replace($fs->getContent('/server.properties', 262144), ['level-name' => $folder]))->throw();
    }

    /** @return array<string, int> Archives in the main folder of the server with their size */
    public static function archives(array $listing): array
    {
        return array_column(array_filter($listing, fn ($entry) => ($entry['file'] ?? false) && !($entry['symlink'] ?? true)
            && preg_match('/\.zip\z/i', $entry['name'])), 'size', 'name');
    }

    public static function validName(string $name): bool
    {
        return preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9 ._-]{0,59}(?<![ .])\z/', $name) === 1 && !in_array(strtolower($name), [...self::OTHER, 'server'], true)
            && !preg_match(RuntimeSwitch::ASIDE, $name);
    }

    /**
     * @param  'activate'|'rename'|'delete'|'import'  $do
     * @param  string  $name  Folder of the world, or the archive to import
     */
    public static function preview(Server $server, User $user, string $do, string $name, string $to = ''): array
    {
        $plan = Operations::basePlan($server, $user, 'world');
        if (!$user->can('minecraft.settings', $server)) {
            throw new Problem('permission');
        }
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $listing = $fs->getDirectory('/');
        $root = array_column($listing, 'name');
        $active = self::active($fs, $root);
        $folders = array_values(array_intersect(array_map(fn ($part) => $name.$part, self::DIMENSIONS), $root));
        if ($do === 'import') {
            $size = self::archives($listing)[$name] ?? throw new Problem('world_missing');
            if ($size > Plan::MAX_TOTAL) {
                throw new Problem('world_large');
            }
            Operations::checkSpace($server, $size);
        } elseif (!in_array($name, array_column(self::list($server), 'folder'), true)) {
            throw new Problem('world_missing');
        }
        if (in_array($do, ['rename', 'import'], true)) {
            if (!self::validName($to)) {
                throw new Problem('world_name');
            }
            if (array_intersect(array_map(fn ($part) => strtolower($to.$part), self::DIMENSIONS), array_map(strtolower(...), $root))) {
                throw new Problem('world_exists', ['name' => $to]);
            }
        }
        if (($do === 'activate' || ($do === 'rename' && $active === $name)) && !in_array('server.properties', $root, true)) {
            throw new Problem('no_properties');
        }
        $before = $after = Operations::inventory($server->uuid);
        $loaderBefore = $loaderAfter = Operations::loaderPack($server->uuid);

        return $plan + compact('before', 'after', 'loaderBefore', 'loaderAfter')
            + ['world' => compact('do', 'name', 'to', 'folders', 'active') + ['server' => $server->uuid, 'temporary' => 'mm-import-'.substr($plan['request'], 0, 8)]];
    }

    /** @param  ?string  $game  Minecraft version of the server */
    public static function apply(Server $server, array $world, ?string $game): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $renamed = fn (string $folder) => $world['to'].substr($folder, strlen($world['name']));
        match ($world['do']) {
            'activate' => self::activate($fs, $world['name']),
            'delete' => self::delete($fs, $server, $world),
            'rename' => $fs->renameFiles('/', array_map(fn ($folder) => ['from' => $folder, 'to' => $renamed($folder)], $world['folders']))->throw(),
            'import' => self::import($fs, $world, $game),
        };
        if ($world['do'] === 'rename' && $world['active'] === $world['name']) {
            self::activate($fs, $world['to']);
        }
    }

    /** Name of the folder for deleted worlds. As long as it does not exist, the worlds can still be moved back. */
    private static function trash(array $world): string
    {
        return str_replace('import', 'delete', $world['temporary']);
    }

    /** Moves the world away first, because Wings goes on deleting even if the panel no longer waits for it. */
    private static function delete(DaemonFileRepository $fs, Server $server, array $world): void
    {
        $fs->createDirectory($world['temporary'], '/')->throw();
        $fs->renameFiles('/', array_map(fn ($folder) => ['from' => $folder, 'to' => "$world[temporary]/$folder"], $world['folders']))->throw();
        $fs->renameFiles('/', [['from' => $world['temporary'], 'to' => self::trash($world)]])->throw();
        rescue(fn () => $fs->getHttpClient()->timeout(60)
            ->post("/api/servers/{$server->uuid}/files/delete", ['root' => '/', 'files' => [self::trash($world)]])->throw());
    }

    /**
     * Wings follows "../" and symbolic links while unpacking, so such an archive could replace any file of the server.
     * Only plain zip files are accepted, because their list of contents can be checked beforehand. Everything unusual is refused.
     *
     * @param  string  $tail  End of the archive with the complete list
     */
    public static function safe(string $tail, int $size): bool
    {
        $end = strrpos($tail, "PK\x05\x06");
        if ($end === false || strlen($tail) < $end + 22) {
            return false;
        }
        ['disk' => $disk, 'count' => $count, 'length' => $length, 'start' => $start, 'comment' => $comment] = unpack('Vdisk/x2/vcount/Vlength/Vstart/vcomment', $tail, $end + 4);
        $at = $end - $length;
        if ($disk !== 0 || $at < 0 || $end + 22 + $comment !== strlen($tail) || $start + $length !== $size - strlen($tail) + $end
            || substr($tail, max(0, $end - 20), 4) === "PK\x06\x07") {
            return false;
        }
        for ($i = 0; $i < $count; $i++) {
            if ($at + 46 > $end || substr($tail, $at, 4) !== "PK\x01\x02") {
                return false;
            }
            $entry = unpack('vname/vextra/vcomment/x4/Vmode', $tail, $at + 28);
            $name = substr($tail, $at + 46, $entry['name']);
            if (!in_array($entry['mode'] >> 28, [0, 4, 8], true) || preg_match('~\A/|[\\\\\x00]|(?:\A|/)\.\.(?:/|\z)~', $name)) {
                return false;
            }
            $at += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
        }

        return $count > 0 && $at === $end;
    }

    /**
     * Wings guesses the format from content and name, in random order. A file can be zip and tar at once,
     * and the entries of the tar part would never have been checked.
     *
     * @param  string  $head  First 512 bytes
     */
    public static function tar(string $head): bool
    {
        // Go reads an empty checksum as 0, and a block with bytes above 127 can really have that sum.
        $sum = trim(explode("\0", trim(substr($head, 148, 8), " \0"))[0]);
        $bytes = unpack('C*', substr_replace($head, '        ', 148, 8));
        $signed = array_map(fn ($byte) => $byte > 127 ? $byte - 256 : $byte, $bytes);

        return preg_match('/\A[0-7]*\z/', $sum) === 1 && in_array(octdec($sum), [array_sum($bytes), array_sum($signed)], true);
    }

    /** Reads the archive once through the panel and keeps only its end. */
    private static function inspect(DaemonFileRepository $fs, Server $server, string $name): bool
    {
        $response = $fs->getHttpClient()->timeout(65)->withOptions(['stream' => true])
            ->get("/api/servers/{$server->uuid}/files/contents", ['file' => '/'.$name])->throw();
        $body = $response->toPsrResponse()->getBody();
        $head = $tail = '';
        $size = 0;
        while (!$body->eof()) {
            $piece = $body->read(1048576);
            $size += strlen($piece);
            $head = strlen($head) < 512 ? substr($head.$piece, 0, 512) : $head;
            $tail .= $piece;
            if (strlen($tail) > 16777216) {
                $tail = substr($tail, -8388608);
            }
        }

        return str_starts_with($head, "PK\x03\x04") && !self::tar($head) && self::safe($tail, $size);
    }

    /** First step of an import: checks the archive and moves it into an empty folder, under a name that says nothing but zip. */
    public static function stage(Server $server, array $world): void
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        if (!self::inspect($fs, $server, $world['name'])) {
            throw new Problem('world_unsafe');
        }
        $fs->createDirectory($world['temporary'], '/')->throw();
        $fs->renameFiles('/', [['from' => $world['name'], 'to' => "$world[temporary]/".self::ARCHIVE]])->throw();
    }

    /** Second step: everything is unpacked into that folder and only moved if it is a world. */
    private static function import(DaemonFileRepository $fs, array $world, ?string $game): void
    {
        $temporary = $world['temporary'];
        try {
            // The job itself ends after 80 seconds.
            $fs->getHttpClient()->timeout(65)->post("/api/servers/{$world['server']}/files/decompress", ['root' => "/$temporary", 'file' => self::ARCHIVE])->throw();
        } catch (ConnectionException) {
            throw new Problem('world_slow', ['folder' => $temporary]);
        } catch (RequestException) {
            throw new Problem('world_archive');
        }
        $fs->renameFiles('/', [['from' => "$temporary/".self::ARCHIVE, 'to' => $world['name']]])->throw();
        $content = array_column($fs->getDirectory("/$temporary"), null, 'name');
        $source = $temporary;
        if (!isset($content['level.dat'])) {
            $found = array_values(array_filter(array_keys($content), fn ($name) => ($content[$name]['directory'] ?? false) && !($content[$name]['symlink'] ?? true)
                && !preg_match('/_(?:nether|the_end)\z/', $name) && in_array('level.dat', array_column($fs->getDirectory("/$temporary/$name"), 'name'), true)));
            if (count($found) !== 1) {
                throw new Problem('world_archive');
            }
            $source = "$temporary/$found[0]";
        }
        $version = self::details($fs, $source)['version'];
        if (LoaderProfiles::valid($version) && $game !== null && version_compare($version, $game, '>')) {
            throw new Problem('world_newer', ['world' => $version, 'game' => $game]);
        }
        $moves = [['from' => $source, 'to' => $world['to']]];
        foreach ($source === $temporary ? [] : ['_nether', '_the_end'] as $part) {
            if ($content[basename($source).$part]['directory'] ?? false) {
                $moves[] = ['from' => $source.$part, 'to' => $world['to'].$part];
            }
        }
        $fs->renameFiles('/', $moves)->throw();
        if ($source !== $temporary) {
            // The world is in place, so a leftover folder must not undo the import.
            rescue(fn () => $fs->deleteFiles('/', [$temporary])->throw());
        }
    }

    /** Folder of a finished change that is still there, for example because deleting it failed or takes longer. */
    public static function leftover(Server $server, array $world): ?string
    {
        $root = rescue(fn () => array_column(app(DaemonFileRepository::class)->setServer($server)->getDirectory('/'), 'name'), []);

        return array_values(array_intersect([$world['temporary'], self::trash($world)], $root))[0] ?? null;
    }

    /** Takes back what an interrupted change left behind. Returns false if a world is already deleted and only the backup has it. */
    public static function undo(Server $server, array $world): bool
    {
        $fs = app(DaemonFileRepository::class)->setServer($server);
        $root = array_column($fs->getDirectory('/'), 'name');
        if ($world['do'] === 'import' && in_array($world['temporary'], $root, true)) {
            if (!in_array($world['name'], $root, true) && in_array(self::ARCHIVE, array_column($fs->getDirectory('/'.$world['temporary']), 'name'), true)) {
                $fs->renameFiles('/', [['from' => "$world[temporary]/".self::ARCHIVE, 'to' => $world['name']]])->throw();
            }
            // Wings may still be unpacking into it.
            rescue(fn () => $fs->deleteFiles('/', [$world['temporary']])->throw());
        }
        if ($world['do'] === 'delete') {
            if (in_array($world['temporary'], $root, true)) {
                $moved = array_intersect($world['folders'], array_column($fs->getDirectory('/'.$world['temporary']), 'name'));
                if ($moved) {
                    $fs->renameFiles('/', array_map(fn ($folder) => ['from' => "$world[temporary]/$folder", 'to' => $folder], array_values($moved)))->throw();
                }
                $fs->deleteFiles('/', [$world['temporary']])->throw();
            } elseif (array_diff($world['folders'], $root)) {
                return false;
            }
        }
        if ($world['do'] === 'rename') {
            $moves = [];
            foreach ($world['folders'] as $folder) {
                $new = $world['to'].substr($folder, strlen($world['name']));
                if (in_array($new, $root, true) && !in_array($folder, $root, true)) {
                    $moves[] = ['from' => $new, 'to' => $folder];
                }
            }
            if ($moves) {
                $fs->renameFiles('/', $moves)->throw();
            }
        }
        if (in_array($world['do'], ['rename', 'activate'], true) && in_array('server.properties', $root, true)) {
            self::activate($fs, $world['active']);
        }

        return true;
    }
}
