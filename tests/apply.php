<?php

// A modpack on a Paper server, from the preview to the last job. Required by panel.php, which brings $wings (a small Wings) and check().
use App\Enums\{ContainerStatus, ServerState};
use App\Models\{Egg, EggVariable, Node, Server, ServerVariable, Subuser, User};
use App\Repositories\Daemon\{DaemonFileRepository, DaemonServerRepository};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Bus, Cache, DB, Http};
use MinecraftManager\{ApplyPlan, LoaderPack, LoaderProfiles, Operations, RuntimeSwitch, Unlock};

DB::beginTransaction();
$eggsBefore = config('minecraft-manager.eggs');
cache()->flush();
Bus::fake([ApplyPlan::class, Unlock::class]);
$user = fn (string $name) => tap((new User)->forceFill(['uuid' => (string) Str::uuid(), 'username' => $name, 'email' => "$name@example.test", 'password' => 'x']))->saveQuietly();
[$boss, $helper] = [$user('pack-owner'), $user('pack-helper')];
$node = tap((new Node)->forceFill(['uuid' => (string) Str::uuid(), 'name' => 'n', 'fqdn' => 'node.test', 'scheme' => 'http', 'daemon_token_id' => 'a', 'daemon_token' => 'b']))->saveQuietly();
$egg = function (string $name, array $variables): Egg {
    $egg = tap((new Egg)->forceFill(['uuid' => (string) Str::uuid(), 'name' => $name, 'author' => 'a@example.test', 'tags' => ['minecraft'],
        'docker_images' => ['Java 21' => "java:$name"], 'startup_commands' => ['Default' => "start $name"]]))->saveQuietly();
    foreach ($variables as $key => $value) {
        (new EggVariable)->forceFill(['egg_id' => $egg->id, 'name' => $key, 'description' => '', 'env_variable' => $key, 'default_value' => $value, 'rules' => ['nullable', 'string']])->saveQuietly();
    }

    return $egg;
};
$paper = $egg('paper', ['MINECRAFT_VERSION' => '1.21.4', 'BUILD_NUMBER' => '100', 'PROJECT' => 'paper', 'SERVER_JARFILE' => 'server.jar', 'USER_AGENT' => '']);
$fabric = $egg('fabric', ['MC_VERSION' => 'latest', 'LOADER_VERSION' => 'latest', 'FABRIC_VERSION' => 'latest', 'SERVER_JARFILE' => 'server.jar']);
config(['minecraft-manager.eggs' => ['paper' => [$paper->uuid], 'fabric' => [$fabric->uuid]]]);
$target = tap((new Server)->forceFill(['uuid' => (string) Str::uuid(), 'uuid_short' => 'packtest', 'name' => 'Pack', 'description' => '', 'owner_id' => $boss->id, 'node_id' => $node->id, 'egg_id' => $paper->id,
    'status' => null, 'memory' => 0, 'swap' => 0, 'disk' => 0, 'io' => 500, 'cpu' => 0, 'startup' => 'own start', 'image' => 'own/java:21', 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 5]))->saveQuietly();
$rights = ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'backup.read', 'backup.create', 'minecraft.content'];
(new Subuser)->forceFill(['user_id' => $helper->id, 'server_id' => $target->id, 'permissions' => $rights])->saveQuietly();

// An installation leaves the start file or fails. $installs says how the next ones end.
$installs = [];
$daemon = new class extends DaemonServerRepository {
    public ?Closure $install = null;
    public function getState(int $timeout = 1): ?ContainerStatus { return ContainerStatus::Offline; }
    public function reinstall(): void { ($this->install)(); }
};
$daemon->install = function () use (&$installs, $wings, $target) {
    $works = array_shift($installs) ?? true;
    $wings->tree += $works ? ['server.jar' => 'new..'] : [];
    DB::table('servers')->where('id', $target->id)->update(['status' => $works ? null : ServerState::ReinstallFailed->value]);
};
app()->instance(DaemonServerRepository::class, $daemon);
app()->instance(DaemonFileRepository::class, $wings);

$zip = new ZipArchive;
$zip->open($path = tempnam(sys_get_temp_dir(), 'pack'), ZipArchive::OVERWRITE);
$jarHash = hash('sha512', 'aaaaa');
$zip->addFromString('modrinth.index.json', json_encode(['game' => 'minecraft', 'formatVersion' => 1, 'dependencies' => ['minecraft' => '1.21.1', 'fabric-loader' => '0.16.0'],
    'files' => [['path' => 'mods/a.jar', 'fileSize' => 5, 'hashes' => ['sha512' => $jarHash], 'downloads' => ['https://cdn.modrinth.com/data/modaaaaa/versions/1/a.jar']]]]));
$zip->addFromString('overrides/config/a.toml', 'ccccc');
$zip->addFromString('overrides/bluemap/core.conf', 'bbbbb');
$zip->close();
$archive = file_get_contents($path);
unlink($path);
$zip->open($path = tempnam(sys_get_temp_dir(), 'pack'), ZipArchive::OVERWRITE);
$zip->addFromString('modrinth.index.json', json_encode(['game' => 'minecraft', 'formatVersion' => 1, 'dependencies' => ['minecraft' => '1.21.1', 'forge' => '52.0.1'],
    'files' => [['path' => 'mods/f.jar', 'fileSize' => 5, 'hashes' => ['sha512' => $jarHash], 'downloads' => ['https://example.test/f.jar']]]]));
$zip->close();
$foreign = file_get_contents($path);
unlink($path);
$piece = function (string $data) {
    return function ($request) use ($data) {
        [$from, $to] = sscanf($request->header('Range')[0], 'bytes=%d-%d');

        return Http::response(substr($data, $from, $to - $from + 1), 206);
    };
};
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake([
    'http://wings.test/*' => function ($request) use ($wings) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
        $file = trim($query['file'] ?? '', '/');
        if (str_contains($request->url(), '/files/write')) {
            if ($wings->failing && str_ends_with($file, '.conf')) {
                return Http::response('', 500);
            }
            for ($folder = dirname($file); $folder !== '.'; $folder = dirname($folder)) {
                $wings->tree += [$folder => null];
            }
            $wings->tree[$file] = $request->body();

            return Http::response('', 204);
        }

        return isset($wings->tree[$file]) ? Http::response($wings->tree[$file]) : Http::response('', 404);
    },
    '*/sync' => Http::response('', 204),
    'https://api.modrinth.com/v2/project/packtest/version*' => Http::response([['id' => 'release2', 'project_id' => 'packtest', 'version_type' => 'release', 'game_versions' => ['1.21.1'], 'loaders' => ['forge'], 'version_number' => '2.0', 'files' => [['primary' => true, 'url' => 'https://cdn.modrinth.com/data/packtest/versions/release2/p.mrpack', 'size' => strlen($foreign), 'hashes' => ['sha512' => hash('sha512', $foreign)]]]], ['id' => 'release1', 'project_id' => 'packtest', 'version_type' => 'release', 'version_number' => '1.0', 'game_versions' => ['1.21.1'],
        'loaders' => ['fabric'], 'files' => [['primary' => true, 'url' => 'https://cdn.modrinth.com/data/packtest/versions/release1/p.mrpack', 'size' => strlen($archive), 'hashes' => ['sha512' => hash('sha512', $archive)]]]]]),
    'https://api.modrinth.com/v2/project/packtest*' => Http::response(['id' => 'packtest', 'project_type' => 'modpack', 'title' => 'Pack']),
    'https://cdn.modrinth.com/data/packtest/versions/release2/*' => $piece($foreign),
    'https://cdn.modrinth.com/data/packtest/*' => $piece($archive),
    'https://cdn.modrinth.com/data/modaaaaa/*' => $piece('aaaaa'),
    'https://meta.fabricmc.net/v2/versions/game' => Http::response([['version' => '1.21.1', 'stable' => true]]),
    'https://meta.fabricmc.net/v2/versions/loader/*' => Http::response([['loader' => ['version' => '0.16.0']]]),
    'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json' => Http::response(['versions' => [['id' => '1.21.1', 'type' => 'release', 'url' => 'https://piston-meta.mojang.com/1.21.1.json']]]),
    'https://piston-meta.mojang.com/1.21.1.json' => Http::response(['javaVersion' => ['majorVersion' => 21]]),
]);

$fresh = fn () => Server::findOrFail($target->id);
$plan = fn (User $who) => LoaderPack::preview($fresh(), $who, 'packtest');
/** Queues a pack and runs the jobs after the backup. The callback may change something before each of them. */
$run = function (?Closure $before = null) use ($fresh, $boss, $plan): object {
    Operations::submit($fresh(), $boss, $plan($boss), false);
    $id = DB::table('mm_operations')->latest('id')->value('id');
    $saved = json_decode(DB::table('mm_operations')->where('id', $id)->value('plan'), true);
    check($saved['save'] === true, 'a change of the software always makes a backup');
    DB::table('mm_operations')->where('id', $id)->update(['state' => 'download']);
    return work($id, $before);
};
function work(int $id, ?Closure $before = null): object
{
    for ($i = 0; $i < 20; $i++) {
        $row = DB::table('mm_operations')->where('id', $id)->first();
        if (!$row->active || $row->state === 'blocked') {
            return $row;
        }
        $job = new ApplyPlan($id);
        try {
            $before && $before($row->state);
            $job->handle();
        } catch (Throwable $e) {
            $job->failed($e);
        }
    }

    return $row;
}
$old = ['server.jar' => 'old..', 'server.properties' => "level-name=world\n", 'world' => null, 'world/level.dat' => 'level', 'plugins' => null, 'plugins/mm-managed1-v1.jar' => 'ppppp',
    'config' => null, 'config/a.toml' => 'mine!', 'bluemap' => null, 'bluemap/core.conf' => 'mine!', 'mods' => null, 'mods/a.jar' => 'mine!'];
$managed = ['managed1' => ['id' => 'managed1', 'version' => 'v1', 'title' => 'P', 'number' => '1', 'enabled' => true, 'size' => 5, 'hash' => hash('sha512', 'ppppp'), 'url' => 'https://cdn.modrinth.com/data/managed1/versions/v1/p.jar']];
$reset = function (array $tree) use ($wings, $target, $paper, $managed) {
    $wings->tree = $tree;
    DB::table('mm_operations')->where('server', $target->uuid)->delete();
    DB::table('server_variables')->where('server_id', $target->id)->delete();
    DB::table('servers')->where('id', $target->id)->update(['egg_id' => $paper->id, 'startup' => 'own start', 'image' => 'own/java:21', 'status' => null]);
    if (isset($tree['plugins/mm-managed1-v1.jar'])) {
        DB::table('mm_operations')->insert(['request' => (string) Str::uuid(), 'actor' => 1, 'server' => $target->uuid, 'active' => null, 'state' => 'done',
            'plan' => json_encode(['after' => $managed, 'loaderAfter' => null]), 'created_at' => now(), 'updated_at' => now()]);
    }
};
$isOld = function (array $tree) use ($wings, $fresh): bool {
    $files = fn (array $entries) => collect($entries)->except('server.jar')->sortKeys()->all();
    $server = $fresh();

    return $files($wings->tree) === $files($tree) && LoaderProfiles::kind($server) === 'paper' && LoaderProfiles::game($server) === '1.21.4'
        && $server->image === 'own/java:21' && $server->startup === 'own start';
};

$reset($old);
$row = $run();
$folder = json_decode($row->plan, true)['aside']['folder'];
$server2 = $fresh();
check($row->state === 'done' && LoaderProfiles::kind($server2) === 'fabric' && LoaderProfiles::game($server2) === '1.21.1' && LoaderProfiles::version($server2) === '0.16.0'
    && $server2->image === 'java:fabric' && $server2->startup === 'start fabric', 'a pack changes Paper to Fabric '.$row->state.$row->plan);
check($wings->tree['mods/a.jar'] === 'aaaaa' && $wings->tree['bluemap/core.conf'] === 'bbbbb' && $wings->tree['config/a.toml'] === 'mine!' && !isset($wings->tree['world/level.dat'])
    && $wings->tree["$folder/world/level.dat"] === 'level' && $wings->tree["$folder/plugins/mm-managed1-v1.jar"] === 'ppppp' && $wings->tree["$folder/mods/a.jar"] === 'mine!', 'files of the pack are new, old folders are set aside');
check(Operations::inventory($target->uuid) === [], 'plugins of the old software are no longer managed');
check(Operations::loaderPack($target->uuid)['id'] === 'packtest' && LoaderProfiles::packs($server2) === ['fabric'], 'the pack is known and from now on only its software counts');

// Rights: a helper without the permission for the software gets nowhere, not even with the plan of the owner.
$reset($old);
$denied = function (Closure $try, string $label) {
    try {
        $try();
    } catch (MinecraftManager\Problem $e) {
        check($e->data()['key'] === 'permission', $label);

        return;
    }
    check(false, $label);
};
$denied(fn () => $plan($helper), 'preview needs the permission for the software');
$denied(fn () => Operations::submit($fresh(), $helper, ['actor' => $helper->id] + $plan($boss), false), 'a plan of somebody else is no way around it');
$target->subusers()->update(['permissions' => json_encode([...$rights, 'startup.update', 'startup.docker-image', 'settings.reinstall', 'minecraft.software'])]);
Operations::submit($fresh(), $helper, $plan($helper), false);
$target->subusers()->update(['permissions' => json_encode($rights)]);
$id = DB::table('mm_operations')->latest('id')->value('id');
DB::table('mm_operations')->where('id', $id)->update(['state' => 'download']);
$row = work($id);
check($row->state === 'failed-download' && json_decode($row->plan, true)['error']['key'] === 'permission' && $isOld($old), 'the job checks the permission again');

$reset($old);
$installs = [false, true];
$row = $run();
check($row->state === 'reverted' && $isOld($old), 'a failed installation brings back software, settings and folders '.$row->state.json_encode($wings->tree));
$reset($old);
$wings->failing = true;
$row = $run();
$wings->failing = false;
check($row->state === 'reverted' && $isOld($old), 'also after an error while writing');

$reset($old);
$row = $run(function ($state) use ($wings) { $wings->tree += $state === 'download' ? ['late' => null] : []; });
check($row->state === 'failed-download' && json_decode($row->plan, true)['error']['key'] === 'outdated' && $isOld($old + ['late' => null]), 'a folder that appeared after the preview stops the change');
$reset($own = $old + ['server' => null, 'server/notes.txt' => 'mine!']);
$installs = [false];
$row = $run();
check($row->state === 'reverted' && $isOld($own), 'a folder named server comes back with its files');
$reset($old);
$installs = [false, false];
$row = $run();
$folder = json_decode($row->plan, true)['aside']['folder'];
check($row->state === 'blocked' && !isset($wings->tree['world']) && $wings->tree["$folder/world/level.dat"] === 'level' && $wings->tree["$folder/mods/a.jar"] === 'mine!', 'the old software is missing, so the world stays aside');
DB::table('mm_operations')->where('id', $row->id)->update(['state' => 'rollback']);
$row = work($row->id);
check($row->state === 'reverted' && $isOld($old), 'another attempt does not delete files of the owner with the same name');
$reset($old);
$row = $run(function ($state) use ($wings) { $wings->stuck = $state === 'download'; });
check($row->state === 'reverted' && $isOld($old), 'folders that could not be moved keep their files');

// The folders are back already, but the last step was lost.
$reset($old);
$installs = [false];
$row = $run();
DB::table('mm_operations')->where('id', $row->id)->update(['state' => 'rollback', 'active' => $target->uuid]);
$row = work($row->id);
check($row->state === 'reverted' && $isOld($old), 'undoing twice changes nothing');
$reset($same = ['config/a.toml' => 'ccccc'] + $old);
$installs = [false];
$row = $run();
check($row->state === 'reverted' && $isOld($same), 'settings that equal those of the pack stay');

$refused = function (string $key, string $label) use ($plan, $boss) {
    try {
        $plan($boss);
    } catch (MinecraftManager\Problem $e) {
        check($e->data()['key'] === $key, "$label: ".$e->data()['key']);

        return;
    }
    check(false, $label);
};
$reset($old);
$wings->links = ['world'];
$wings->tree['world'] = 'link';
$refused('folder_link', 'a linked world is refused');
$wings->links = [];
$reset($old + ['.hidden' => null, '.hidden/level.dat' => 'x', 'old-paper-20260101-000000' => null, 'old-paper-20260101-000000/level.dat' => 'x']);
check(!array_diff(['.hidden', 'old-paper-20260101-000000'], $plan($boss)['aside']['folders']), 'worlds are set aside whatever their folder is called');
DB::table('server_variables')->insert(['server_id' => $target->id, 'variable_id' => $paper->variables()->firstWhere('env_variable', 'MINECRAFT_VERSION')->id, 'variable_value' => 'latest']);
$refused('world_latest', 'a world on the newest version is refused');
$wings->tree = ['server.jar' => 'old..'];
DB::table('mm_operations')->where('server', $target->uuid)->delete();
check($plan($boss)['aside']['folders'] === [], 'without a world the newest version does not matter');

// The newest release is for Forge and cannot be installed, the one for Fabric can.
$reset($old);
config(['minecraft-manager.eggs.forge' => [$egg('forge', [])->uuid]]);
cache()->flush();
check($plan($boss)['runtime']['kind'] === 'fabric', 'other software of the same pack is tried');
config(['minecraft-manager.eggs.fabric' => []]);
cache()->flush();
$refused('pack_source', 'and the first reason is shown if nothing fits');
DB::rollBack();
config(['minecraft-manager.eggs' => $eggsBefore]);
