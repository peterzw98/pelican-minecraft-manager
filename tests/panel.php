<?php

// Execute only inside the disposable Panel container from tests/panel.sh.
use App\Models\{Egg, Node, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use MinecraftManager\Filament\Server\Pages\{GameSettings, Modpacks, Mods, Players, Plugins, Software};
use Livewire\Livewire;
use MinecraftManager\{CurseForge, Download, Java, Modrinth};

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__.'/run.php';

try {
    Filament::setCurrentPanel(Filament::getPanel('server'));
    check(in_array(Plugins::class, Filament::getCurrentPanel()->getPages(), true), 'page registered');
    foreach ([Software::class, Modpacks::class, Mods::class, GameSettings::class, Players::class] as $entry) {
        check(in_array($entry, Filament::getCurrentPanel()->getPages(), true), 'page registered '.$entry);
    }
    check(!in_array(Plugins::class, Filament::getPanel('admin')->getPages(), true), 'admin unchanged');

    $owner = (new User)->forceFill(['id'=>71]);
    auth()->setUser($owner);
    $server = (new Server)->forceFill(['status'=>null, 'id'=>11, 'uuid'=>'server-a', 'uuid_short'=>'abc12345', 'name'=>'Survival', 'owner_id'=>71]);
    $egg = (new Egg)->forceFill(['uuid'=>'paper-test', 'tags'=>['minecraft']]);
    $server->setRelation('egg', $egg)->setRelation('node', (new Node)->forceFill(['maintenance_mode'=>false]))
        ->setRelation('transfer', null)->setRelation('subusers', collect())
        ->setRelation('variables', collect([
            (object)['env_variable'=>'MINECRAFT_VERSION','server_value'=>'1.21.4'],
            (object)['env_variable'=>'PROJECT','server_value'=>'paper'],
        ]));
    Filament::setTenant($server, isQuiet: true);
    check(!Plugins::canAccess(), 'unapproved tenant');
    check(!Modpacks::canAccess() && !Software::canAccess(), 'all pages follow the approval');
    config(['minecraft-manager.eggs.paper'=>['paper-test']]);
    check(Plugins::canAccess(), 'owner');
    auth()->setUser((new User)->forceFill(['id'=>72]));
    check(!Plugins::canAccess(), 'foreign user');
    $server->setRelation('subusers', collect([(object)['user_id'=>72, 'permissions'=>[]]]));
    check(!Plugins::canAccess(), 'subuser without file.read');
    $server->setRelation('subusers', collect([(object)['user_id'=>73, 'permissions'=>['file.read']]]));
    auth()->setUser((new User)->forceFill(['id'=>73]));
    check(Plugins::canAccess(), 'subuser with file.read');
    auth()->setUser($owner);
    $server->node->maintenance_mode = true;
    check(!Plugins::canAccess(), 'maintenance');
    $server->node->maintenance_mode = false;

    app()->instance(DaemonFileRepository::class, new class extends DaemonFileRepository {
        public function getDirectory(string $path): array
        {
            check($path === '/plugins' && $this->server->uuid === 'server-a', 'tenant directory');
            return [['file'=>true, 'symlink'=>false, 'name'=>'demo.jar']];
        }
    });
    Http::preventStrayRequests();
    $hit = ['project_id'=>'abc12345','server_side'=>'required','title'=>'Demo','description'=>'<script>bad()</script>'];
    config(['queue.default'=>'sync']);
    check(!MinecraftManager\Operations::permitted($server, $owner), 'database queue required');
    config(['queue.default'=>'database']);
    check(MinecraftManager\Operations::permitted($server, $owner), 'owner allowed on any approved server');
    config(['minecraft-manager.eggs.paper'=>[]]);
    check(!MinecraftManager\Operations::permitted($server, $owner), 'other eggs stay excluded');
    config(['minecraft-manager.eggs.paper'=>['paper-test']]);
    $entry = ['id'=>'abc12345', 'version'=>'correct1', 'title'=>'Demo', 'enabled'=>true];
    $files = new class extends DaemonFileRepository {
        public function getDirectory(string $path): array
        {
            return $path === '/' ? [['name'=>'plugins']] : [['file'=>true, 'symlink'=>false, 'name'=>'demo-1.0.jar']];
        }
    };
    $original = app(DaemonFileRepository::class);
    app()->instance(DaemonFileRepository::class, $files);
    rejects(fn () => MinecraftManager\Operations::rejectDuplicates($server, [], ['abc12345'=>$entry]), 'own copy of the plugin blocks installation');
    MinecraftManager\Operations::rejectDuplicates($server, [], ['abc12345'=>['title'=>'Another'] + $entry]);
    check(true, 'other own plugins do not block');
    app()->instance(DaemonFileRepository::class, $original);
    check(!MinecraftManager\Operations::permitted($server, (new User)->forceFill(['id'=>73])), 'subuser without permissions');
    $rights = ['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'backup.read', 'backup.create', 'minecraft.content'];
    $server->setRelation('subusers', collect([(object)['user_id'=>75, 'permissions'=>$rights], (object)['user_id'=>76, 'permissions'=>array_slice($rights, 0, -1)]]));
    $sub = (new User)->forceFill(['id'=>75]);
    check(MinecraftManager\Operations::permitted($server, $sub) && !MinecraftManager\Operations::permitted($server, $sub, software: true), 'subuser may change content, not software');
    check(!MinecraftManager\Operations::permitted($server, (new User)->forceFill(['id'=>76])), 'file permissions alone are not enough');
    Illuminate\Support\Facades\DB::beginTransaction();
    foreach ([App\Enums\ServerState::ReinstallFailed, App\Enums\ServerState::InstallFailed] as $state) {
        $server->status = $state;
        check(!MinecraftManager\Operations::permitted($server, $owner) && !Software::canAccess(), 'failed installation without a change stays closed');
    }
    Illuminate\Support\Facades\DB::table('mm_operations')->insert(['server'=>'server-a', 'active'=>'server-a', 'actor'=>71, 'request'=>'recover-test', 'state'=>'blocked', 'plan'=>'{}', 'created_at'=>now(), 'updated_at'=>now()]);
    check(MinecraftManager\Operations::permitted($server, $owner) && Software::canAccess(), 'failed installation leaves the way out open');
    rejects(fn () => MinecraftManager\Operations::basePlan($server, $owner, 'install'), 'but no further change');
    $server->status = App\Enums\ServerState::Installing;
    check(Software::canAccess() && MinecraftManager\Operations::permitted($server, $owner), 'own installation keeps the page and the way out open');
    rejects(fn () => MinecraftManager\Operations::guard($server, $owner, ['server'=>'server-a', 'actor'=>71]), 'but no step of a change runs into an installation');
    Illuminate\Support\Facades\DB::table('mm_operations')->where('request', 'recover-test')->update(['state'=>'writing']);
    (new MinecraftManager\ApplyPlan(Illuminate\Support\Facades\DB::table('mm_operations')->where('request', 'recover-test')->value('id')))->failed(null);
    check(str_contains(Illuminate\Support\Facades\DB::table('mm_operations')->where('request', 'recover-test')->value('plan'), 'technical'), 'technical failure has a reason');
    $server->status = App\Enums\ServerState::RestoringBackup;
    check(!MinecraftManager\Operations::permitted($server, $owner), 'a running restore stays closed');
    $server->status = null;
    Illuminate\Support\Facades\DB::rollBack();
    $jar = fn (string $mime) => app()->instance(DaemonFileRepository::class, new class($mime) extends DaemonFileRepository {
        public function __construct(private string $mime) {}
        public function getDirectory(string $path): array { return [['name'=>'server.jar', 'mime'=>$this->mime]]; }
    });
    $paper = ['kind'=>'paper', 'game'=>'1.21.8', 'environment'=>['SERVER_JARFILE'=>'server.jar']];
    $jar('application/java-archive');
    check(MinecraftManager\RuntimeSwitch::finished($server, $paper), 'installed server');
    $jar('text/html; charset=utf-8');
    try {
        MinecraftManager\RuntimeSwitch::finished($server, $paper);
        throw new LogicException('Expected a failed installation');
    } catch (RuntimeException $exception) {
        check($exception->getMessage() === 'Installation failed', 'error page instead of server.jar');
    }
    app()->instance(DaemonFileRepository::class, $original);
    $disk = new class extends DaemonFileRepository {
        public array $files = ['mods/a.jar'=>5, 'mods/own.jar'=>5, 'scripts/x/y/a.zs'=>5, 'scripts/x/b.zs'=>5, 'packs/1/a'=>5, 'packs/own.txt'=>5];
        public array $folders = ['mods', 'scripts', 'scripts/x', 'scripts/x/y', 'packs', 'packs/1', 'mine'];
        public function getDirectory(string $path): array
        {
            $path = trim($path, '/');
            $inside = fn ($entry) => (dirname($entry) === '.' ? '' : dirname($entry)) === $path;
            return [...array_map(fn ($name) => ['name'=>basename($name), 'directory'=>true, 'file'=>false, 'symlink'=>false], array_values(array_filter($this->folders, $inside))),
                ...array_map(fn ($name) => ['name'=>basename($name), 'directory'=>false, 'file'=>true, 'symlink'=>false, 'size'=>5], array_values(array_filter(array_keys($this->files), $inside)))];
        }
        public function deleteFiles(?string $root, array $files): Illuminate\Http\Client\Response
        {
            foreach ($files as $gone) {
                check(!in_array($gone, $this->folders, true) || !$this->getDirectory($gone), "only empty folders are removed: $gone");
                unset($this->files[$gone]);
                $this->folders = array_values(array_diff($this->folders, [$gone]));
            }
            return new Illuminate\Http\Client\Response(new GuzzleHttp\Psr7\Response(204));
        }
    };
    app()->instance(DaemonFileRepository::class, $disk);
    $pack = array_fill_keys(['mods/a.jar', 'scripts/x/y/a.zs', 'scripts/x/b.zs', 'packs/1/a'], ['size'=>5, 'hash'=>'h', 'entry'=>'e']);
    check((new MinecraftManager\Files($server))->converge([], $pack, [], microtime(true) + 5) && array_keys($disk->files) === ['mods/own.jar', 'packs/own.txt']
        && $disk->folders === ['mods', 'packs', 'mine'], 'a removed pack leaves no empty folders');

    // A small Wings: paths with their content, null for folders.
    $wings = new class extends DaemonFileRepository {
        public array $tree = [];
        public bool $failing = false;
        public bool $stuck = false;
        public array $links = [];
        public function getHttpClient(array $headers = []): Illuminate\Http\Client\PendingRequest { return Http::baseUrl('http://wings.test'); }
        private function ok(): Illuminate\Http\Client\Response { return new Illuminate\Http\Client\Response(new GuzzleHttp\Psr7\Response(204)); }
        public function getDirectory(string $path): array
        {
            $path = trim($path, '/');
            $names = array_filter(array_keys($this->tree), fn ($entry) => (dirname($entry) === '.' ? '' : dirname($entry)) === $path);
            return array_map(fn ($entry) => ['name'=>basename($entry), 'directory'=>$this->tree[$entry] === null, 'file'=>$this->tree[$entry] !== null, 'symlink'=>in_array($entry, $this->links, true), 'size'=>5, 'mime'=>str_ends_with($entry, '.jar') ? 'application/java-archive' : 'x'], array_values($names));
        }
        public function getContent(string $path, ?int $notLargerThan = null): string { return $this->tree[trim($path, '/')]; }
        public function putContent(string $path, string $content): Illuminate\Http\Client\Response { $this->tree[trim($path, '/')] = $content; return $this->ok(); }
        public function createDirectory(string $name, string $path): Illuminate\Http\Client\Response { $this->tree[$name] = null; return $this->ok(); }
        public function renameFiles(?string $root, array $files): Illuminate\Http\Client\Response
        {
            if ($this->stuck) {
                throw new RuntimeException('Wings gone');
            }
            foreach ($files as ['from'=>$from, 'to'=>$to]) {
                check(array_key_exists($from, $this->tree) && !array_key_exists($to, $this->tree), "move $from to $to");
                foreach ($this->tree as $path => $content) {
                    if ($path === $from || str_starts_with($path, "$from/")) {
                        unset($this->tree[$path]);
                        $this->tree[$to.substr($path, strlen($from))] = $content;
                    }
                }
            }
            return $this->ok();
        }
        public function deleteFiles(?string $root, array $files): Illuminate\Http\Client\Response
        {
            foreach ($files as $gone) {
                $this->tree = array_filter($this->tree, fn ($path) => $path !== $gone && !str_starts_with($path, "$gone/"), ARRAY_FILTER_USE_KEY);
            }
            return $this->ok();
        }
    };
    app()->instance(DaemonFileRepository::class, $wings);
    Http::fake(['http://wings.test/*' => function ($request) use ($wings) {
        if ($wings->failing) {
            return Http::response('', 500);
        }
        if (str_ends_with($request->url(), '/delete')) {
            $wings->deleteFiles('/', $request['files']);
        } else {
            check(array_key_exists(trim($request['root'], '/').'/'.$request['file'], $wings->tree), 'archive to unpack');
            $wings->tree += [trim($request['root'], '/').'/pack'=>null, trim($request['root'], '/').'/pack/level.dat'=>'x'];
        }
        return Http::response('', 204);
    }]);
    // A small database of its own, because a server of the panel depends on many other rows.
    $default = Illuminate\Support\Facades\DB::getDefaultConnection();
    config(['database.connections.unlock'=>['driver'=>'sqlite', 'database'=>':memory:', 'prefix'=>'']]);
    Illuminate\Support\Facades\DB::setDefaultConnection('unlock');
    foreach (['servers'=>['uuid', 'node_id'], 'nodes'=>['scheme', 'fqdn', 'daemon_connect', 'daemon_listen', 'daemon_token']] as $table => $columns) {
        Illuminate\Support\Facades\Schema::create($table, function ($blueprint) use ($columns) {
            $blueprint->id();
            array_map(fn ($column) => $blueprint->string($column)->nullable(), $columns);
        });
    }
    Illuminate\Support\Facades\DB::table('nodes')->insert(['id'=>1, 'scheme'=>'http', 'fqdn'=>'unlock.test', 'daemon_connect'=>80, 'daemon_listen'=>80, 'daemon_token'=>encrypt('x')]);
    Illuminate\Support\Facades\DB::table('servers')->insert(['id'=>11, 'uuid'=>'server-a', 'node_id'=>1]);
    $answer = 500;
    Http::fake(['*unlock.test*/sync' => function () use (&$answer) { return Http::response('', $answer); }]);
    Illuminate\Support\Facades\Bus::fake([MinecraftManager\Unlock::class]);
    MinecraftManager\Operations::unlock($server);
    check(Illuminate\Support\Facades\Bus::dispatched(MinecraftManager\Unlock::class)->count() === 1, 'unlocking is repeated until the node confirms it');
    $answer = 204;
    MinecraftManager\Operations::unlock($server);
    check(Illuminate\Support\Facades\Bus::dispatched(MinecraftManager\Unlock::class)->count() === 1, 'unlocking is repeated until the node confirms it');
    Illuminate\Support\Facades\DB::setDefaultConnection($default);
    $worlds = ['server.properties'=>"motd=A\nlevel-name=world\n", 'world'=>null, 'world/level.dat'=>'x', 'world_nether'=>null, 'world_nether/level.dat'=>'n', 'new.zip'=>'zip'];
    $world = fn (string $do, string $name = 'world', string $to = '') => ['do'=>$do, 'name'=>$name, 'to'=>$to, 'folders'=>$name === 'world' ? ['world', 'world_nether'] : [],
        'active'=>'world', 'server'=>'server-a', 'temporary'=>'mm-import-12345678'];
    $same = function (array $expected) use ($wings): bool {
        $actual = $wings->tree;
        ksort($actual);
        ksort($expected);
        return $actual === $expected;
    };
    $without = fn (string ...$gone) => array_diff_key($worlds, array_flip($gone));
    $wings->tree = $worlds;
    MinecraftManager\Worlds::apply($server, $world('delete'), '1.21.4');
    check($same($without('world', 'world/level.dat', 'world_nether', 'world_nether/level.dat')), 'deleted world');
    check(!MinecraftManager\Worlds::undo($server, $world('delete')), 'a deleted world is not reported as restored');
    $wings->tree = $worlds;
    check(MinecraftManager\Worlds::undo($server, $world('delete')) && $same($worlds), 'nothing deleted yet');
    $wings->createDirectory('mm-import-12345678', '/');
    $wings->renameFiles('/', [['from'=>'world', 'to'=>'mm-import-12345678/world']]);
    check(MinecraftManager\Worlds::undo($server, $world('delete')) && $same($worlds), 'world moved back after an interruption');
    $wings->failing = true;
    MinecraftManager\Worlds::apply($server, $world('delete'), '1.21.4');
    check(!isset($wings->tree['world/level.dat']) && !MinecraftManager\Worlds::undo($server, $world('delete')), 'an unfinished deletion never brings back half a world');
    $wings->failing = false;
    $wings->tree = $worlds;
    MinecraftManager\Worlds::apply($server, $world('rename', to: 'old'), '1.21.4');
    check(isset($wings->tree['old/level.dat'], $wings->tree['old_nether/level.dat']) && str_contains($wings->tree['server.properties'], 'level-name=old'), 'renamed world');
    check(MinecraftManager\Worlds::undo($server, $world('rename', to: 'old')) && $same($worlds), 'renaming taken back');
    $wings->createDirectory('mm-import-12345678', '/');
    $wings->renameFiles('/', [['from'=>'new.zip', 'to'=>'mm-import-12345678/mm-import.zip']]);
    $staged = $wings->tree;
    MinecraftManager\Worlds::apply($server, $world('import', 'new.zip', 'fresh'), '1.21.4');
    check($same($worlds + ['fresh'=>null, 'fresh/level.dat'=>'x']), 'imported world');
    $wings->tree = $staged;
    check(MinecraftManager\Worlds::undo($server, $world('import', 'new.zip', 'fresh')) && $same($worlds), 'interrupted import keeps the archive');
    $wings->tree = $worlds;
    $wings->createDirectory('mm-delete-12345678', '/');
    check(MinecraftManager\Worlds::leftover($server, $world('delete')) === 'mm-delete-12345678', 'leftover folder is named');
    $wings->tree = $staged;
    $wings->failing = true;
    check(MinecraftManager\Worlds::undo($server, $world('import', 'new.zip', 'fresh')), 'a folder that cannot be deleted does not block the way back');
    $wings->failing = false;
    $wings->tree = $worlds;
    // A modpack changes the software: what does not fit is set aside and comes back if that fails
    $old = $worlds + ['plugins'=>null, 'plugins/a.jar'=>'x', 'config'=>null, 'config/paper.yml'=>'x', 'bluemap'=>null, '.cache2'=>null, 'old-paper-20260101-000000'=>null, 'old-paper-20260101-000000/world'=>null];
    $wings->tree = $old;
    $aside = ['folder'=>'old-paper-20261227-120000', 'folders'=>MinecraftManager\RuntimeSwitch::leftovers($server)];
    check($aside['folders'] === ['bluemap', 'plugins', 'world', 'world_nether'], 'worlds, plugins and unknown folders do not fit a pack');
    MinecraftManager\RuntimeSwitch::setAside($server, $aside);
    check(isset($wings->tree["$aside[folder]/world/level.dat"], $wings->tree["$aside[folder]/plugins/a.jar"], $wings->tree['config/paper.yml'], $wings->tree['server.properties'])
        && MinecraftManager\RuntimeSwitch::leftovers($server) === [] && MinecraftManager\Worlds::list($server) === [], 'old folders are set aside');
    $wings->tree += ['mods'=>null];
    MinecraftManager\RuntimeSwitch::takeBack($server, $aside);
    check($same($old + ['mods'=>null]), 'old folders are back');
    MinecraftManager\RuntimeSwitch::takeBack($server, $aside);
    check($same($old + ['mods'=>null]), 'taking back twice changes nothing');
    $wings->tree = $old;
    $wings->createDirectory($aside['folder'], '/');
    $wings->renameFiles('/', [['from'=>'plugins', 'to'=>"$aside[folder]/plugins"]]);
    MinecraftManager\RuntimeSwitch::takeBack($server, $aside);
    check($same($old), 'half set aside, all taken back');
    MinecraftManager\RuntimeSwitch::setAside($server, $aside);
    $wings->tree += ['world'=>null, 'world/level.dat'=>'new'];
    $blocked = $wings->tree;
    rejects(fn () => MinecraftManager\RuntimeSwitch::takeBack($server, $aside), 'a new world is never overwritten');
    check($same($blocked), 'and nothing was moved');
    $empty = new ReflectionMethod(MinecraftManager\RuntimeSwitch::class, 'requireEmpty');
    $wings->tree = ['old-paper-20261227-120000'=>null, 'old-paper-20261227-120000/world'=>null];
    $empty->invoke(null, $server);
    $wings->tree += ['bluemap'=>null];
    rejects(fn () => $empty->invoke(null, $server), 'the folder with old worlds does not block a later change, others do');
    $wings->tree = $worlds;
    $offline = new class extends DaemonFileRepository {
        public function getDirectory(string $path): array { throw new RuntimeException('offline'); }
    };
    app()->instance(DaemonFileRepository::class, $offline);
    $page = Livewire::test(GameSettings::class);
    check($page->get('unreachable') && $page->get('known') === [], 'settings without the node');
    app()->instance(DaemonFileRepository::class, $wings);
    $page->call('$refresh');
    check(!$page->get('unreachable') && $page->get('data.motd') === 'A' && str_contains($page->html(), 'world_nether'), 'settings come back by themselves');
    Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', 'https://api.purpurmc.org/v2/purpur'), ['versions'=>['1.21.1', '1.21.4', '1.21.10']], 60);
    check(MinecraftManager\Versions::ambiguous('1.21.1') && !MinecraftManager\Versions::ambiguous('1.21.4'), 'Purpur version that cannot be installed again');
    // Interface for plugins that create servers
    $known = config('minecraft-manager.eggs');
    $purpur = (new Egg)->forceFill(['uuid'=>(string) Illuminate\Support\Str::uuid(), 'author'=>'a@example.test', 'name'=>'Purpur', 'tags'=>['minecraft'], 'features'=>['eula'],
        'docker_images'=>['Java 21'=>'example/java:21'], 'startup_commands'=>['Default'=>'java -jar server.jar'], 'config_files'=>'{}', 'config_startup'=>'{}', 'config_stop'=>'stop']);
    $purpur->save();
    foreach (['MINECRAFT_VERSION'=>'latest', 'BUILD_NUMBER'=>'latest', 'DL_PATH'=>'https://example.test/x.jar'] as $variable => $default) {
        $purpur->variables()->create(['name'=>$variable, 'description'=>'', 'env_variable'=>$variable, 'default_value'=>$default, 'rules'=>['string'], 'user_viewable'=>true, 'user_editable'=>true]);
    }
    config(['minecraft-manager.eggs'=>['purpur'=>[$purpur->uuid], 'misc'=>['other']] + array_map(fn () => [], $known)]);
    foreach (['1.21.10'=>[], '1.21.4'=>['7', '8']] as $game => $builds) {
        Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', "https://api.purpurmc.org/v2/purpur/$game"), ['builds'=>['all'=>$builds]], 60);
    }
    Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', 'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json'), ['versions'=>array_map(
        fn ($game) => ['id'=>$game, 'type'=>'release', 'url'=>"https://piston-meta.mojang.com/$game.json"], ['1.21.10', '1.21.4', '1.21.1'])], 60);
    Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', 'https://piston-meta.mojang.com/1.21.4.json'), ['javaVersion'=>['majorVersion'=>21]], 60);
    check(MinecraftManager\NewServer::kinds() === ['purpur'=>'Purpur'] && MinecraftManager\NewServer::kind($purpur) === 'purpur', 'new servers only with approved eggs');
    Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', 'https://fill.papermc.io/v3/projects/paper'), ['versions'=>['1.21'=>['1.21.10', '1.21.4', '1.21.1']]], 60);
    Http::fake(['https://fill.papermc.io/v3/projects/paper/versions/1.21.4/*' => Http::response([]), 'https://fill.papermc.io/v3/projects/paper/versions/1.21.1/*' => Http::sequence()->push('', 500)->push([['id'=>3]]),
        'https://fill.papermc.io/v3/projects/paper/versions/1.21.10/*' => Http::response([['id'=>4]])]);
    try {
        MinecraftManager\NewServer::games('paper');
        throw new LogicException('incomplete list accepted');
    } catch (RuntimeException) {
        check(true, 'no incomplete list of versions');
    }
    check(MinecraftManager\NewServer::games('paper') === ['1.21.10', '1.21.1'], 'new servers skip versions without a finished build');
    Illuminate\Support\Facades\Cache::forget('mm:versions:'.hash('sha256', 'https://fill.papermc.io/v3/projects/paper'));
    $ready = MinecraftManager\NewServer::settings('purpur', '1.21.4');
    check($ready === ['egg_id'=>$purpur->id, 'image'=>'example/java:21', 'startup'=>'java -jar server.jar',
        'environment'=>['MINECRAFT_VERSION'=>'1.21.4', 'BUILD_NUMBER'=>'8', 'DL_PATH'=>'']], 'new servers get a fixed build');
    rejects(fn () => MinecraftManager\NewServer::settings('purpur', '1.21.10'), 'no server without a finished build');
    rejects(fn () => MinecraftManager\NewServer::settings('purpur', '9.9.9'), 'no server with an unknown version');
    check(MinecraftManager\NewServer::packs('x') === [], 'no modpacks without software for them');
    rejects(fn () => MinecraftManager\NewServer::pack('abc12345'), 'no modpack without software for it');
    $row = fn (string $server, ?string $active) => ['server'=>$server, 'active'=>$active, 'request'=>(string) Illuminate\Support\Str::uuid(), 'actor'=>1, 'state'=>'done', 'plan'=>'{}'];
    Illuminate\Support\Facades\DB::table('mm_operations')->insert([$row('moved-a', null), $row('moved-a', 'moved-a'), $row('moved-c', null)]);
    MinecraftManager\NewServer::moved('moved-a', 'moved-b');
    check(Illuminate\Support\Facades\DB::table('mm_operations')->where('server', 'like', 'moved-%')->orderBy('id')->pluck('server')->all() === ['moved-b', 'moved-a', 'moved-c'], 'history follows the files');
    Illuminate\Support\Facades\DB::table('mm_operations')->where('server', 'like', 'moved-%')->delete();
    $list = fn (string $url, mixed $data) => Illuminate\Support\Facades\Cache::put('mm:versions:'.hash('sha256', $url), $data, 60);
    $list('https://piston-meta.mojang.com/mc/game/version_manifest_v2.json', ['versions'=>array_map(fn ($game) => ['id'=>$game, 'type'=>'release', 'url'=>"https://piston-meta.mojang.com/$game.json"], ['1.20.1', '1.12.2', '1.7.10'])]);
    $maven = 'https://maven.minecraftforge.net/net/minecraftforge/forge/maven-metadata.xml';
    $list($maven, implode('', array_map(fn ($build) => "<version>$build</version>", ['1.20.1-47.4.10', '1.12.2-14.23.5.2847', '1.12.2-14.23.5.2860', '1.12.2-14.23.5.2864', '1.7.10-10.13.4.1614'])));
    check(MinecraftManager\Versions::games('forge') === ['1.20.1', '1.12.2'] && MinecraftManager\Versions::builds('forge', '1.12.2') === ['14.23.5.2864', '14.23.5.2860'], 'Forge 1.12.2 only with builds that are safe');
    Illuminate\Support\Facades\Cache::forget('mm:versions:'.hash('sha256', $maven));
    $needs = new ReflectionMethod(MinecraftManager\Operations::class, 'needsBackup');
    check($needs->invoke(null, ['runtime'=>[]]) && !$needs->invoke(null, ['runtime'=>[], 'first'=>true]), 'only the first installation needs no backup');
    $purpur->delete();
    config(['minecraft-manager.eggs'=>$known]);
    foreach (['https://piston-meta.mojang.com/mc/game/version_manifest_v2.json', 'https://piston-meta.mojang.com/1.21.4.json'] as $url) {
        Illuminate\Support\Facades\Cache::forget('mm:versions:'.hash('sha256', $url));
    }
    $page = Livewire::test(GameSettings::class);
    check(str_contains($page->html(), 'world_nether') && str_contains($page->html(), 'motd'), 'settings page lists worlds');
    check(!MinecraftManager\Operations::allowed($server, (new User)->forceFill(['id'=>75]), ['world'=>[]]), 'worlds need the permission for settings');
    $vanished = (object)['active'=>'server-a', 'state'=>'backup', 'updated_at'=>now()->subHour()];
    check(MinecraftManager\Operations::stuck($vanished) && !MinecraftManager\Operations::stuck((object)(['updated_at'=>now()] + (array)$vanished)), 'a vanished backup job does not lock forever');
    app()->instance(DaemonFileRepository::class, $original);
    check(app(App\Services\Servers\ServerConfigurationStructureService::class) instanceof MinecraftManager\LockedConfiguration, 'start lock registered');
    Http::fake([
        'https://api.modrinth.com/v2/projects*' => Http::response([
            ['id'=>'abc12345','server_side'=>'required'], ['id'=>'unknown1','server_side'=>'unknown'],
        ]),
        'https://api.modrinth.com/v2/search*' => Http::sequence()->push(['hits'=>[$hit, ['project_id'=>'unknown1'] + $hit, ['server_side'=>'unsupported'] + $hit]])->push([], 429, ["Retry-After"=>"75"]),
        'https://api.modrinth.com/v2/project/abc12345/version*' => Http::response($versions),
    ]);
    app()->setLocale('de');
    view()->share('errors', new Illuminate\Support\ViewErrorBag());
    $catalog = new Modrinth;
    $found = $catalog->search('Demo', '1.21.4', 'paper', 'plugin');
    check(array_keys($found['items']) === ['abc12345', 'unknown1'], 'search keeps plugins without information about servers and drops client ones');
    $catalog->search('Demo', '1.21.4', 'paper', 'plugin');
    check(count(Http::recorded()) === 2, 'cached requests');

    // The production image has no PHPUnit, so inspect the rendered HTML instead of using assertSee().
    $offers = fn ($page, string $action) => str_contains(html_entity_decode($page->html(), ENT_QUOTES), "mountAction('$action'");
    $page = Livewire::test(Plugins::class)->set('tableSearch', 'Demo');
    check(str_contains($page->html(), '&lt;script&gt;') && !str_contains($page->html(), '<script>bad()'), 'render and escape');
    check($offers($page, 'install'), 'install offered');
    $page->set('tableSearch', '')->set('activeTab', 'installed');
    check(str_contains($page->html(), 'demo.jar') && str_contains($page->html(), 'Manuell hinzugefügt'), 'unmanaged file listed');
    check(!$offers($page, 'remove') && !$offers($page, 'install'), 'unmanaged file not editable');

    $build = fn (int $id, array $more = []) => $more + ['id'=>$id, 'projectId'=>31, 'name'=>"1.$id", 'visibility'=>'public', 'channel'=>['name'=>'Release'],
        'platformDependencies'=>['PAPER'=>['1.21.4']], 'pluginDependencies'=>['PAPER'=>[['projectId'=>12, 'required'=>true], ['projectId'=>null, 'required'=>false]]],
        'downloads'=>['PAPER'=>['fileInfo'=>['name'=>'Via.jar', 'sizeBytes'=>9, 'sha256Hash'=>str_repeat('a', 64)], 'externalUrl'=>null,
            'downloadUrl'=>'https://hangarcdn.papermc.io/plugins/Via/Via/versions/1/PAPER/Via.jar']]];
    $project = ['id'=>31, 'name'=>'Via', 'namespace'=>['owner'=>'Via', 'slug'=>'Via'], 'visibility'=>'public', 'avatarUrl'=>'https://example.com/a.png'];
    $external = ['fileInfo'=>null, 'externalUrl'=>'https://example.com/a.jar', 'downloadUrl'=>null];
    Http::fake([
        'https://hangar.papermc.io/api/v1/projects?*' => Http::response(['pagination'=>['count'=>1], 'result'=>[$project, ['visibility'=>'hidden', 'id'=>32] + $project]]),
        'https://hangar.papermc.io/api/v1/projects/31' => Http::response($project),
        'https://hangar.papermc.io/api/v1/projects/Via/versions*' => Http::response(['result'=>[$build(9, ['channel'=>['name'=>'Snapshot']]), $build(8, ['platformDependencies'=>['PAPER'=>['1.8']]]), $build(7)]]),
        'https://hangar.papermc.io/api/v1/projects/33' => Http::response(['id'=>33, 'namespace'=>['owner'=>'Via', 'slug'=>'Ext']] + $project),
        'https://hangar.papermc.io/api/v1/projects/Ext/versions*' => Http::response(['result'=>[$build(6, ['projectId'=>33, 'downloads'=>['PAPER'=>$external]])]]),
    ]);
    $page = Livewire::test(Plugins::class)->set('activeTab', 'hangar');
    check(str_contains($page->html(), 'https://hangar.papermc.io/Via/Via') && !str_contains($page->html(), 'example.com') && $offers($page, 'install'), 'Hangar catalog');
    $found = (new MinecraftManager\Hangar)->resolve('hg-31', null, '1.21.4');
    check($found['version'] === 'hg-7' && $found['hash'] === str_repeat('a', 64) && $found['requires'] === ['hg-12'=>null] && $found['title'] === 'Via', 'Hangar release');
    try {
        (new MinecraftManager\Hangar)->resolve('hg-33', null, '1.21.4');
        check(false, 'external Hangar file');
    } catch (DomainException $e) {
        check(str_contains($e->getMessage(), 'fremde Seite'), 'external Hangar file refused');
    }

    // The plan holds download URLs and hashes, so the browser must not be able to replace it.
    try {
        Livewire::test(Plugins::class)->set('proposal', 'other');
        throw new LogicException('Expected locked property');
    } catch (\Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException) {
        check(true, 'proposal locked');
    }

    config(['queue.default'=>'sync']);
    $page = Livewire::test(Plugins::class)->set('tableSearch', 'Demo');
    check(str_contains($page->html(), 'Datenbank-Queue') && str_contains($page->html(), '&lt;script&gt;')
        && !$offers($page, 'install'), 'read-only server offers no changes');
    config(['queue.default'=>'database']);

    foreach (['other', 'another'] as $term) {
        try {
            (new Modrinth)->search($term, '1.21.4', 'paper', 'plugin');
            throw new LogicException('Expected provider refusal');
        } catch (RuntimeException $exception) {
            check(in_array($exception->getMessage(), ['Catalog unavailable', 'Request limit'], true), 'provider cooldown');
        }
    }
    // CurseForge: key first, mirror only if enabled, key only for CurseForge itself.
    check(!CurseForge::available() && !str_contains(Livewire::test(Plugins::class)->html(), 'CurseForge'), 'CurseForge is off by default');
    rejects(fn () => (new CurseForge)->search('x', '1.21.4', 'paper', 'plugin'), 'no request without permission');
    $mod = ['id'=>11, 'gameId'=>432, 'classId'=>5, 'name'=>'<b>Foreign</b>', 'summary'=>'s', 'allowModDistribution'=>true, 'links'=>['websiteUrl'=>'javascript:alert(1)'], 'logo'=>['thumbnailUrl'=>'https://other.invalid/x.png'], 'latestFiles'=>[]];
    $file = ['id'=>22, 'modId'=>11, 'isAvailable'=>true, 'displayName'=>'Foreign 1.0.jar', 'fileName'=>'foreign-1.0.jar', 'releaseType'=>1, 'fileLength'=>10, 'gameVersions'=>['1.21.4'],
        'hashes'=>[['algo'=>2, 'value'=>'x'], ['algo'=>1, 'value'=>sha1('0123456789')]], 'downloadUrl'=>'https://edge.forgecdn.net/files/0/22/foreign-1.0.jar',
        'dependencies'=>[['modId'=>33, 'relationType'=>3], ['modId'=>33, 'relationType'=>3], ['modId'=>44, 'relationType'=>2]]];
    $answers = ['files'=>[['releaseType'=>2, 'id'=>23] + $file, ['gameVersions'=>['1.21.4', 'Client'], 'id'=>24] + $file, $file]];
    $serve = function (string $base) use (&$answers, $mod) { return ["$base/mods/search*" => Http::response(['data'=>[$mod, ['id'=>12, 'name'=>'Client', 'latestFiles'=>[['gameVersions'=>['Client']]]] + $mod], 'pagination'=>['totalCount'=>2]]),
        "$base/mods/11/files*" => function () use (&$answers) { return Http::response(['data'=>$answers['files']]); }, "$base/mods/11" => fn () => Http::response(['data'=>$mod])]; };
    Http::fake($serve('https://api.curse.tools/v1') + $serve('https://api.curseforge.com/v1') + [
        'https://edge.forgecdn.net/files/0/22/*' => Http::response('', 302, ['Location'=>'https://mediafilez.forgecdn.net/files/0/22/foreign-1.0.jar']),
        'https://edge.forgecdn.net/files/0/66/*' => Http::response('', 302, ['Location'=>'https://other.invalid/files/a.jar']),
        'https://edge.forgecdn.net/files/0/77/*' => Http::response('', 401),
        'https://mediafilez.forgecdn.net/*' => Http::response('0123456789', 206),
    ]);
    $sent = fn (string $host) => array_values(array_filter(Http::recorded()->map(fn ($pair) => $pair[0])->all(), fn ($request) => parse_url($request->url(), PHP_URL_HOST) === $host));
    config(['minecraft-manager.curseforge.mirror'=>true]);
    $found = (new CurseForge)->search('', '1.21.4', 'paper', 'plugin');
    check(array_keys($found['items']) === ['cf-11'] && $found['items']['cf-11']['url'] === null && $found['items']['cf-11']['icon'] === null, 'CurseForge search');
    check(count($sent('api.curse.tools')) === 1 && !$sent('api.curseforge.com'), 'mirror without a key');
    $page = Livewire::test(Plugins::class)->set('activeTab', 'curseforge');
    check(str_contains($page->html(), '&lt;b&gt;Foreign') && !str_contains($page->html(), 'javascript:') && $offers($page, 'install'), 'CurseForge tab');
    config(['minecraft-manager.curseforge.key'=>'test-key']);
    $entry = (new CurseForge)->resolve('cf-11', null, '1.21.4', 'paper');
    check($entry['version'] === 'cf-22' && $entry['requires'] === ['cf-33'=>null] && $entry['number'] === 'Foreign 1.0', 'newest stable server file');
    check($sent('api.curseforge.com')[0]->header('x-api-key') === ['test-key'] && count($sent('api.curse.tools')) === 1, 'key goes to CurseForge, mirror stays unused');
    @unlink(Download::path($entry));
    check(file_get_contents(Download::file($entry, microtime(true) + 5)) === '0123456789', 'download through the redirect');
    check($sent('edge.forgecdn.net')[0]->header('x-api-key') === ['test-key'] && !$sent('mediafilez.forgecdn.net')[0]->hasHeader('x-api-key'), 'key stays off the file server');
    unlink(Download::path($entry));
    (new CurseForge)->search('', null, ['fabric', 'quilt'], 'modpack');
    check(Http::recorded(fn ($request) => str_contains(urldecode($request->url()), 'modLoaderTypes=[4,5]'))->isNotEmpty(), 'several loaders in one search');
    try {
        Download::file(['hash'=>str_repeat('b', 40)] + $entry, microtime(true) + 5);
        throw new LogicException('Expected checksum');
    } catch (RuntimeException $exception) {
        check($exception->getMessage() === 'Checksum', 'wrong SHA-1 refused');
    }
    try {
        Download::file(['url'=>'https://edge.forgecdn.net/files/0/66/a.jar'] + $entry, microtime(true) + 5);
        throw new LogicException('Expected refusal');
    } catch (RuntimeException $exception) {
        check($exception->getMessage() === 'Download address' && !$sent('other.invalid'), 'foreign redirect refused');
    }
    rejects(fn () => Download::file(['url'=>'https://edge.forgecdn.net/files/0/77/a.jar'] + $entry, microtime(true) + 5), 'download without a valid key');
    cache()->flush();
    $answers['files'] = [['downloadUrl'=>null] + $file];
    rejects(fn () => (new CurseForge)->resolve('cf-11', null, '1.21.4', 'paper'), 'missing download address');
    $manifest = json_encode(['minecraft'=>['version'=>'1.21.1']]);
    $zip64 = pack('vvPP', 1, 16, strlen($manifest), strlen($manifest));
    $local = "PK\3\4".pack('vvvVVVVvv', 45, 0, 0, 0, crc32($manifest), 0xFFFFFFFF, 0xFFFFFFFF, 13, 20).'manifest.json'.$zip64.$manifest;
    $central = "PK\1\2".pack('vvvvVVVVvvvvvVV', 45, 45, 0, 0, 0, crc32($manifest), 0xFFFFFFFF, 0xFFFFFFFF, 13, 20, 0, 0, 0, 0, 0).'manifest.json'.$zip64;
    $archive = $local.$central."PK\5\6".pack('vvvvVVv', 0, 0, 1, 1, strlen($central), strlen($local), 0);
    Http::fake(['https://cdn.modrinth.com/zip64' => function ($request) use ($archive) {
        [$from, $to] = sscanf($request->header('Range')[0], 'bytes=%d-%d');

        return Http::response(substr($archive, $from, $to - $from + 1), 206);
    }]);
    check(Download::contents('https://cdn.modrinth.com/zip64', strlen($archive), 'manifest.json')['manifest']['minecraft']['version'] === '1.21.1', 'archive with Zip64 sizes');
    // A Java 21 server must refuse a plugin whose own class needs Java 25, whatever its bundled libraries need.
    $jar = function (array $files): string {
        $zip = new ZipArchive;
        $zip->open($path = tempnam(sys_get_temp_dir(), 'jar'), ZipArchive::OVERWRITE);
        foreach ($files as $name => $text) {
            $zip->addFromString($name, $text);
        }
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    };
    $class = fn (int $java) => "\xCA\xFE\xBA\xBE\0\0".pack('n', $java + 44).str_repeat('x', 50);
    $jars = [
        'bukkit' => $jar(['lib/A.class'=>$class(8), 'lib/B.class'=>$class(8), 'me/Demo.class'=>$class(25), 'plugin.yml'=>"name: Demo\nmain: me.Demo\n"]),
        'library' => $jar(['lib/A.class'=>$class(25), 'lib/B.class'=>$class(25), 'me/Demo.class'=>$class(21), 'plugin.yml'=>"main: 'me.Demo'\n"]),
        'fabric' => $jar(['a/A.class'=>$class(8), 'me/Demo.class'=>$class(25), 'fabric.mod.json'=>'{"entrypoints":{"main":[{"adapter":"x","value":"me.Demo::init"}]}}']),
        'mixins' => $jar(['a/A.class'=>$class(21), 'fabric.mod.json'=>'{"entrypoints":{"client":["me.Client"]}}']),
        'forge' => $jar(['META-INF/versions/25/a/A.class'=>$class(25), 'a/A.class'=>$class(17), 'a/B.class'=>$class(21), 'a/C.class'=>$class(21)]),
        'empty' => $jar(['a.txt'=>'x']),
        'broken' => str_repeat('x', 100),
    ];
    Http::fake(['https://cdn.modrinth.com/jar/*' => function ($request) use ($jars) {
        [$from, $to] = sscanf($request->header('Range')[0], 'bytes=%d-%d');

        return Http::response(substr($jars[basename($request->url())], $from, $to - $from + 1), 206);
    }]);
    $entry = fn (string $name, bool $enabled = true) => ['title'=>'Demo', 'number'=>'7.4', 'enabled'=>$enabled, 'hash'=>sha1($name), 'size'=>strlen($jars[$name]), 'url'=>"https://cdn.modrinth.com/jar/$name"];
    foreach ([['bukkit', 'paper', 25], ['library', 'paper', 21], ['fabric', 'fabric', 25], ['mixins', 'fabric', 21], ['forge', 'forge', 21], ['forge', 'neoforge', 21], ['empty', 'forge', 0]] as [$name, $loader, $needs]) {
        check(Java::needs($entry($name), $loader) === $needs, "Java of $name for $loader");
    }
    $java21 = 'ghcr.io/pelican-eggs/yolks:java_21';
    foreach ([false=>'Der Server läuft mit Java 21', true=>'Nach dem Wechsel läuft der Server mit Java 21'] as $switch => $text) {
        try {
            Java::check([$entry('bukkit')], $java21, 'paper', (bool) $switch);
            throw new LogicException('Expected refusal');
        } catch (DomainException $exception) {
            check(str_contains($exception->getMessage(), 'Demo braucht in der Version 7.4 Java 25') && str_contains($exception->getMessage(), $text), 'unsuitable Java refused');
        }
    }
    Java::check([$entry('bukkit', false), $entry('library'), $entry('empty'), $entry('broken')], $java21, 'paper');
    Java::check([$entry('bukkit')], 'ghcr.io/pelican-eggs/yolks:java_25', 'paper');
    Java::check([$entry('bukkit')], 'example.org/own:latest', 'paper');
    check(true, 'suitable, disabled and unknown accepted');
    Http::fake(['https://api.curseforge.com/v1/mods/55' => Http::response(['data'=>['id'=>55, 'allowModDistribution'=>false] + $mod])]);
    rejects(fn () => (new CurseForge)->resolve('cf-55', null, '1.21.4', 'paper'), 'author forbids downloads');
    config(['minecraft-manager.curseforge'=>['key'=>'', 'mirror'=>false]]);

    $signal = fn () => cache('illuminate:queue:restart');
    MinecraftManager\Providers\MinecraftManagerProvider::refreshWorkers();
    check($signal() !== null, 'workers restart after an update');
    cache()->forget('illuminate:queue:restart');
    MinecraftManager\Providers\MinecraftManagerProvider::refreshWorkers();
    check($signal() === null, 'but only once');
    config(['minecraft-manager.curseforge.mirror'=>true]);
    MinecraftManager\Providers\MinecraftManagerProvider::refreshWorkers();
    check($signal() !== null, 'and after changed settings');
    config(['minecraft-manager.curseforge.mirror'=>false]);
    check(Modrinth::AGENT === 'Pelican-MinecraftManager/'.json_decode(file_get_contents(dirname((new ReflectionClass(Modrinth::class))->getFileName(), 2).'/plugin.json'))->version, 'one version number');

    check(Plugins::canAccess() && !Mods::canAccess() && !Modpacks::canAccess(), 'paper shows plugins only');
    $before = config('minecraft-manager.eggs');
    config(['minecraft-manager.eggs.forge'=>['f'], 'minecraft-manager.eggs.fabric'=>['g']]);
    check(MinecraftManager\LoaderProfiles::packs($server) === ['fabric', 'forge'] && Modpacks::canAccess() && !Mods::canAccess(), 'paper shows packs for software with an egg');
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    Http::fake(['https://api.modrinth.com/*' => Http::response(['hits'=>[], 'total_hits'=>0])]);
    $html = Livewire::test(Modpacks::class)->set('tableSearch', 'Pack')->html();
    check(!str_contains($html, 'Hangar'), 'Hangar has no packs');
    check(str_contains($html, 'läuft mit Paper') && Http::recorded(fn ($request) => str_contains(urldecode($request->url()), '["categories:fabric","categories:forge"]'))->isNotEmpty(), 'packs for both loaders with a note');
    config(['minecraft-manager.eggs.paper'=>[], 'minecraft-manager.eggs.spigot'=>['paper-test']]);
    check(!Modpacks::canAccess(), 'no packs for Spigot');
    config(['minecraft-manager.eggs.spigot'=>[], 'minecraft-manager.eggs.forge'=>['paper-test']]);
    check(MinecraftManager\LoaderProfiles::packs($server) === ['forge'] && !str_contains(Livewire::test(Modpacks::class)->html(), 'läuft mit'), 'forge keeps its own packs');
    config(['minecraft-manager.eggs'=>$before]);
    $kind = fn (array $index) => (new ReflectionMethod(MinecraftManager\LoaderPack::class, 'kind'))->invoke(null, $index, ['fabric', 'forge', 'neoforge']);
    check($kind(['dependencies'=>['minecraft'=>'1.20.1', 'forge'=>'47.2.0']]) === 'forge' && $kind(['dependencies'=>['fabric-loader'=>'0.16.0']]) === 'fabric'
        && $kind(['minecraft'=>['modLoaders'=>[['id'=>'neoforge-21.1.1', 'primary'=>true]]]]) === 'neoforge' && $kind(['dependencies'=>['quilt-loader'=>'1']]) === 'fabric', 'software of a pack');
    config(['minecraft-manager.eggs.paper'=>[], 'minecraft-manager.eggs.forge'=>['paper-test']]);
    check(!Plugins::canAccess() && Mods::canAccess() && Modpacks::canAccess() && Software::canAccess(), 'forge shows mods and modpacks only');
    check(MinecraftManager\LoaderProfiles::folder($server) === 'mods', 'mods folder');
    check(str_contains(Livewire::test(Modpacks::class)->set('activeTab', 'installed')->html(), 'Nichts installiert'), 'modpack page');
    config(['minecraft-manager.eggs.paper'=>['paper-test'], 'minecraft-manager.eggs.forge'=>[]]);
    $page = Livewire::test(Software::class);
    check(str_contains($page->html(), '1.21.4') && $offers($page, 'switch'), 'owner may change the software');
    auth()->setUser($sub);
    check(!$offers(Livewire::test(Software::class), 'switch'), 'subuser without software permission');
    auth()->setUser($owner);


    // Overview, menu and Spigot
    $nav = function () use ($server) {
        app()->forgetScopedInstances();
        Filament::setCurrentPanel(Filament::getPanel('server'));
        Filament::setTenant($server, isQuiet: true);

        return collect(Filament::getCurrentPanel()->getNavigation())->mapWithKeys(fn ($group) => [(string) $group->getLabel() => collect($group->getItems())->map(fn ($item) => class_basename($item->getKey()))->values()->all()])->all();
    };
    $server->exists = true;
    $menu = $nav();
    check(app(\Filament\Navigation\NavigationManager::class) instanceof MinecraftManager\Navigation, 'own menu in use');
    check($menu[''] === ['Overview', 'Console', 'Players', 'Plugins', 'FileResource', 'BackupResource'], 'important pages on top');
    check(array_slice($menu['Konfiguration'], 0, 3) === ['GameSettings', 'Software', 'Startup'] && in_array('SubuserResource', $menu['Konfiguration'], true)
        && in_array('DatabaseResource', $menu['Konfiguration'], true) && in_array('ActivityResource', $menu['Weitere'], true), 'other pages in groups');
    check(array_keys($menu) === ['', 'Konfiguration', 'Weitere'], 'order of the groups');
    config(['minecraft-manager.eggs.paper'=>[]]);
    $plain = $nav();
    check(array_keys($plain) === [''] && !in_array('Overview', $plain[''], true) && in_array('ActivityResource', $plain[''], true), 'menu of other games unchanged');
    $count = fn (array $groups) => count(array_merge(...array_values($groups)));
    check($count($plain) + 5 === $count($menu), 'no page is lost');
    config(['minecraft-manager.eggs.paper'=>['paper-test']]);

    $answers = function (string $state, array $log = ['[12:00:00 INFO]: <b>Hi</b>']) {
        // Laravel keeps earlier fakes, so start from scratch.
        Http::swap(new Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['*/logs*' => Http::response(['data'=>$log]), '*/power' => Http::response('', 202), '*/commands' => Http::response('', 204),
            '*/api/servers/server-a' => Http::response(['state'=>$state, 'utilization'=>['uptime'=>7200000, 'cpu_absolute'=>38, 'memory_bytes'=>3000000000, 'disk_bytes'=>8000000000]]),
            'https://sessionserver.mojang.com/*' => Http::response('', 404)]);
        cache()->forget('servers.server-a.resources');
    };
    $server->forceFill(['cpu'=>200, 'memory'=>6000, 'disk'=>20000, 'backup_limit'=>3]);
    $server->node->forceFill(['fqdn'=>'node.test', 'scheme'=>'http', 'daemon_connect'=>8080, 'daemon_token'=>encrypt('x')]);
    $server->setRelation('allocation', (new App\Models\Allocation)->forceFill(['ip'=>'127.0.0.1', 'port'=>$pingPort, 'show_port'=>true]));
    $listing = new class extends DaemonFileRepository {
        public function getDirectory(string $path): array
        {
            return array_map(fn ($name) => ['name'=>$name, 'directory'=>!str_contains($name, '.'), 'file'=>str_contains($name, '.'), 'symlink'=>false, 'modified'=>'2026-12-26T10:00:00Z', 'size'=>10],
                ['/'=>['server.properties', 'usercache.json', 'ops.json', 'plugins', 'world', 'logs'], '/plugins'=>['a.jar', 'b.jar'], '/world'=>['level.dat', 'playerdata'],
                    '/world/playerdata'=>['069a79f4-44e9-4726-a5be-fca90e38aaf5.dat']][$path] ?? []);
        }
        public function getContent(string $path, ?int $notLargerThan = null): string
        {
            $notch = ['uuid'=>'069a79f4-44e9-4726-a5be-fca90e38aaf5', 'name'=>'Notch'];

            return ['/server.properties'=>"level-name=world\ngamemode=survival\ndifficulty=hard\nwhite-list=true\n", '/usercache.json'=>json_encode([$notch]),
                '/ops.json'=>json_encode([$notch]), '/logs/latest.log'=>"[14:02:11] [Server thread/INFO]: Notch joined the game\n"][$path] ?? '';
        }
    };
    app()->instance(DaemonFileRepository::class, $listing);
    auth()->setUser($owner);
    $answers('running');
    $page = Livewire::test(MinecraftManager\Filament\Server\Pages\Overview::class);
    check(str_contains($page->html(), 'Wird geladen') && Http::recorded(fn ($request) => str_contains($request->url(), '/api/servers/'))->isEmpty(), 'overview opens before it asks the server');
    $page->call('load');
    $html = $page->html();
    foreach (['Spieler online: 3 von 20', 'Notch', 'Operator', 'seit 14:02 Uhr', 'Paper 1.21.4', '2 installiert', 'Überleben', 'Schwer', '0 von 3 Plätzen', '&lt;b&gt;Hi&lt;/b&gt;'] as $text) {
        check(str_contains($html, $text), "overview shows $text");
    }
    check(preg_match('~38\s?% / 200\s?%~u', $html) === 1 || !print(substr($html, (int) strpos($html, 'tabular-nums'), 300)), 'CPU and its limit');
    check(str_contains($html, 'wire:poll.15s="$refresh"') && !str_contains($html, 'partiallyRenderSchemaComponent'), 'the whole overview refreshes itself');
    check(!str_contains($html, '<b>Hi</b>'), 'console output is escaped');
    check(!$offers($page, 'exclude_start') && $offers($page, 'exclude_stop') && $offers($page, 'exclude_restart'), 'buttons of a running server');
    $sent = fn (string $path) => Http::recorded(fn ($request) => str_ends_with($request->url(), $path))->map(fn ($pair) => $pair[0]->data())->values()->all();
    $page->set('command', "say a\nstop")->call('sendCommand');
    check(($sent('/commands')[0]['commands'] ?? null) === ['say a stop'] && $page->get('command') === null, 'a line break does not start a second command');
    check(!str_contains($html, 'minecraft-manager::'), 'no missing text while running');
    $page->call('mountAction', 'exclude_kick', [], ['table'=>true, 'recordKey'=>'069a79f4-44e9-4726-a5be-fca90e38aaf5'])->call('callMountedAction');
    check(($sent('/commands')[1]['commands'][0] ?? null) === 'kick Notch', 'player command from the overview');
    $page->call('mountAction', 'exclude_stop');
    check(($sent('/power')[0]['action'] ?? null) === 'stop', 'stop button');
    $answers('offline', ['You need to agree to the EULA in order to run the server.']);
    $page = Livewire::test(MinecraftManager\Filament\Server\Pages\Overview::class)->call('load');
    check(!str_contains($page->html(), 'minecraft-manager::'), 'no missing text while stopped');
    check(str_contains($page->html(), 'Zuletzt gespielt') && str_contains($page->html(), 'Notch') && str_contains($page->html(), 'Minecraft-EULA akzeptiert'), 'overview of a stopped server');
    check($offers($page, 'exclude_start') && !$offers($page, 'exclude_stop'), 'buttons of a stopped server');
    try {
        $page->set('command', 'say a')->call('sendCommand');
    } catch (Throwable) {
    }
    check($sent('/commands') === [], 'no command to a stopped server');

    // Node without an answer
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('down'));
    cache()->forget('servers.server-a.resources');
    $page = Livewire::test(MinecraftManager\Filament\Server\Pages\Overview::class)->call('load');
    $html = $page->html();
    check(str_contains($html, trans('minecraft-manager::strings.empty.unreachable')) && !str_contains($html, 'minecraft-manager::'), 'overview opens while the node is down');
    check(!$offers($page, 'exclude_start') && !$offers($page, 'exclude_stop') && !$offers($page, 'exclude_kill'), 'no power buttons without a state');

    // Everyone sees only what their permissions allow
    $guest = (new User)->forceFill(['id'=>90]);
    $server->setRelation('subusers', collect([(object)['user_id'=>90, 'permissions'=>['control.stop']]]));
    auth()->setUser($guest);
    $answers('running');
    $page = Livewire::test(MinecraftManager\Filament\Server\Pages\Overview::class)->call('load');
    $html = $page->html();
    foreach (['Letzte Konsolenmeldungen', '&lt;b&gt;Hi', 'Backup erstellen', '2 installiert', 'Überleben', 'Operator', 'Befehl eingeben'] as $text) {
        check(!str_contains($html, $text), "hidden without permission: $text");
    }
    check($offers($page, 'exclude_stop') && !$offers($page, 'exclude_restart'), 'only the allowed button');
    try {
        $page->set('command', 'op me')->call('sendCommand');
    } catch (Throwable) {
    }
    check($sent('/commands') === [], 'no command without permission');
    auth()->setUser($owner);

    // The click in the server list
    $open = function (string $referer, string $route = 'filament.server.pages.console') {
        $request = Illuminate\Http\Request::create('http://localhost/server/abc12345/console', 'GET', server: ['HTTP_REFERER'=>$referer]);
        $request->setRouteResolver(fn () => (new Illuminate\Routing\Route('GET', 'x', []))->name($route));

        return (new MinecraftManager\OpenOverview)->handle($request, fn () => response('console'))->headers->get('Location') ?? 'console';
    };
    $list = App\Filament\App\Resources\Servers\Pages\ListServers::getUrl(panel: 'app');
    check(str_ends_with($open("$list?tab=my"), '/overview') && $open('http://localhost/server/abc12345/files') === 'console' && $open($list, 'filament.server.pages.startup') === 'console', 'the server list opens the overview');
    config(['minecraft-manager.eggs.paper'=>[]]);
    check($open($list) === 'console', 'other games open the console');

    // Updates
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::preventStrayRequests();
    $hash = fn (string $char) => str_repeat($char, 128);
    $new = fn (string $project, string $id, string $type = 'release') => ['id'=>$id, 'project_id'=>$project, 'version_number'=>"v-$id", 'version_type'=>$type, 'game_versions'=>['1.21.4'], 'loaders'=>['bukkit'], 'dependencies'=>[],
        'files'=>[['primary'=>true, 'filename'=>'a.jar']]];
    Http::fake(['*/version_files/update' => Http::response([$hash('a')=>$new('aaaaaaaa', 'newer111'), $hash('b')=>$new('bbbbbbbb', 'current1')]), '*' => Http::response('', 500)]);
    $have = fn (string $id, string $version, string $char) => ['id'=>$id, 'version'=>$version, 'title'=>"T-$id", 'number'=>'1', 'hash'=>$hash($char)];
    $inventory = ['aaaaaaaa'=>$have('aaaaaaaa', 'older111', 'a'), 'bbbbbbbb'=>$have('bbbbbbbb', 'current1', 'b'), 'hg-5'=>$have('hg-5', 'hg-1', 'c')];
    check(MinecraftManager\Updates::known($inventory, '1.21.4', 'spigot') === null, 'nothing known before the search');
    $result = MinecraftManager\Updates::find($inventory, '1.21.4', 'spigot');
    check($result === ['found'=>['aaaaaaaa'=>['title'=>'T-aaaaaaaa', 'old'=>'1', 'new'=>'v-newer111']], 'open'=>1], 'updates found, failures counted');
    check(MinecraftManager\Updates::known($inventory, '1.21.4', 'spigot') === $result, 'result is kept for the menu');

    // Spigot
    config(['minecraft-manager.eggs.spigot'=>['paper-test']]);
    $variables = $server->variables;
    $server->setRelation('variables', collect([(object)['env_variable'=>'DL_VERSION', 'server_value'=>'1.21.4']]));
    check(Plugins::canAccess() && !Mods::canAccess() && MinecraftManager\LoaderProfiles::game($server) === '1.21.4', 'Spigot shows plugins');
    $operations = fn () => Illuminate\Support\Facades\DB::table('mm_operations');
    $row = $operations()->insertGetId(['server'=>'server-a', 'active'=>null, 'actor'=>71, 'request'=>'badge-test', 'state'=>'done', 'plan'=>json_encode(['after'=>$inventory]), 'created_at'=>now(), 'updated_at'=>now()]);
    check(Plugins::getNavigationBadge() === '1', 'menu shows the number of updates');
    $operations()->where('id', $row)->delete();
    check(!isset(MinecraftManager\LoaderProfiles::targets()['spigot']), 'no switch to Spigot');
    $answers('offline');
    Http::fake(['https://api.modrinth.com/*' => Http::response(['hits'=>[], 'total_hits'=>0])]);
    $page = Livewire::test(Plugins::class)->set('tableSearch', 'Spi');
    check(!str_contains($page->html(), 'Hangar'), 'Hangar only for Paper');
    check(Http::recorded(fn ($request) => str_contains(urldecode($request->url()), '["categories:spigot","categories:bukkit"]'))->isNotEmpty(), 'catalog asks for Spigot and Bukkit');
    $page = Livewire::test(Software::class);
    check(!$offers($page, 'switch') && str_contains($page->html(), 'Spigot wird vom Egg'), 'software page explains Spigot');
    foreach ([['paper', '1.21.4', '1'], ['spigot', '1.21.5', '']] as $target) {
        try {
            MinecraftManager\RuntimeSwitch::runtime($server, ...$target);
            $key = null;
        } catch (MinecraftManager\Problem $exception) {
            $key = $exception->data()['key'];
        }
        check($key === 'software_spigot', 'no change from or to Spigot');
    }
    // Other eggs, for example FTB: only the pages for every Minecraft server
    config(['minecraft-manager.eggs.spigot'=>[], 'minecraft-manager.eggs.misc'=>['paper-test'], 'minecraft-manager.eggs.forge'=>['f']]);
    $eggName = $server->egg->name;
    $server->egg->name = 'FTB Server';
    check(MinecraftManager\Filament\Server\Pages\Overview::canAccess() && MinecraftManager\Filament\Server\Pages\Players::canAccess() && MinecraftManager\Filament\Server\Pages\GameSettings::canAccess() && !Plugins::canAccess() && !Mods::canAccess() && !Modpacks::canAccess() && !Software::canAccess(), 'other eggs get the design without plugins, mods, packs and software');
    check(MinecraftManager\LoaderProfiles::name($server) === 'FTB Server' && MinecraftManager\LoaderProfiles::game($server) === null && !isset(MinecraftManager\LoaderProfiles::targets()['misc']), 'the egg gives the name, no switch to it');
    $html = Livewire::test(MinecraftManager\Filament\Server\Pages\Overview::class)->call('load')->html();
    check(str_contains($html, 'FTB Server') && !str_contains($html, Plugins::getUrl()) && !str_contains($html, Software::getUrl()), 'overview of another egg');
    foreach ([Software::class, Plugins::class, Mods::class, Modpacks::class] as $page) {
        $target = (fn () => $this->lastState->getResponse()->headers->get('Location'))->call(Livewire::test($page));
        check($target === MinecraftManager\Filament\Server\Pages\Overview::getUrl(), "$page does not apply and leads to the overview");
    }
    config(['minecraft-manager.eggs.misc'=>[], 'minecraft-manager.eggs.paper'=>['paper-test']]);
    $page = Livewire::test(Plugins::class);
    config(['minecraft-manager.eggs.misc'=>['paper-test'], 'minecraft-manager.eggs.paper'=>[]]);
    check(($page->call('$refresh')->effects['redirect'] ?? null) === MinecraftManager\Filament\Server\Pages\Overview::getUrl(), 'an open page leaves too');
    $server->egg->name = $eggName;
    config(['minecraft-manager.eggs.misc'=>[], 'minecraft-manager.eggs.forge'=>[]]);
    $server->setRelation('variables', $variables)->setRelation('subusers', collect())->setRelation('allocation', null);
    config(['minecraft-manager.eggs.spigot'=>[], 'minecraft-manager.eggs.paper'=>['paper-test']]);

    auth()->setUser((new User)->forceFill(['id'=>74]));
    try {
        (new Plugins)->mount();
        throw new LogicException('Expected access denial');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        check($exception->getStatusCode() === 403, 'foreign user refused');
    }
    // Settings in the plugin list, against the real .env of this disposable container
    $envFile = app()->environmentFilePath();
    $envBefore = is_file($envFile) ? file_get_contents($envFile) : null;
    file_put_contents($envFile, "KEEP_ME=\"a b\"\n");
    $settings = new MinecraftManager\MinecraftManagerPlugin;
    $stored = fn () => Dotenv\Dotenv::parse(file_get_contents($envFile));
    $form = function () use ($settings) {
        $page = new class extends \Livewire\Component implements \Filament\Schemas\Contracts\HasSchemas {
            use \Filament\Schemas\Concerns\InteractsWithSchemas;
            public ?array $data = [];
        };

        return \Filament\Schemas\Schema::make($page)->statePath('data')->components($settings->getSettingsForm());
    };
    $submit = function (string $value) use ($form, $settings) {
        $schema = $form();
        $schema->fill(['curseforge_key' => $value]);
        $settings->saveSettings($schema->getState());
    };
    $keep = fn (array $values) => array_intersect_key($values, ['KEEP_ME' => 1, 'MM_CURSEFORGE_KEY' => 1]);
    $submit(' $2a$10$abc/DEF.ghiJKL ');
    check($keep($stored()) === ['KEEP_ME' => 'a b', 'MM_CURSEFORGE_KEY' => '$2a$10$abc/DEF.ghiJKL'], 'key saved without spaces, other values kept');
    try {
        $submit("a\nAPP_KEY=x");
        $refused = false;
    } catch (Illuminate\Validation\ValidationException) {
        $refused = true;
    }
    check($refused && $stored()['MM_CURSEFORGE_KEY'] === '$2a$10$abc/DEF.ghiJKL', 'malformed key refused');
    $submit('');
    check($keep($stored()) === ['KEEP_ME' => 'a b', 'MM_CURSEFORGE_KEY' => ''], 'key removed');
    config(['minecraft-manager.curseforge.key' => 'from-config']);
    check($settings->getSettingsFormData()['curseforge_key'] === 'from-config', 'form shows the current key');
    App\Helpers\ProcessEnv::capture(['MM_CURSEFORGE_KEY' => 'x']);
    check($form()->getFlatFields(withHidden: true)['curseforge_key']->isDisabled(), 'locked if the container sets the key');
    App\Helpers\ProcessEnv::capture([]);
    config(['panel.env_read_only' => true]);
    check($form()->getFlatFields(withHidden: true)['curseforge_key']->isDisabled(), 'locked if .env is read only');
    $shown = function () {
        $mailbox = app(\Filament\Notifications\NotificationMailbox::class);
        $mailbox->flush();

        return collect($mailbox->tryPull())->last()['status'] ?? null;
    };
    check($shown() === 'success', 'a save is confirmed');
    $settings->saveSettings(['curseforge_key' => '$2a$10$abc/DEF.ghiJKL']);
    check($shown() === 'danger' && $stored()['MM_CURSEFORGE_KEY'] === '', 'a failed save is reported');
    config(['panel.env_read_only' => false, 'minecraft-manager.curseforge.key' => '']);
    check((new App\Models\Plugin)->forceFill(['namespace' => 'MinecraftManager', 'class' => 'MinecraftManagerPlugin'])->hasSettings(), 'panel offers the settings');
    // Eggs for each software
    $eggs = [];
    foreach (['Paper A' => ['minecraft'], 'Paper B' => ['minecraft'], 'Forge' => ['minecraft', 'x'], 'Rust' => ['rust']] as $name => $tags) {
        $eggs[$name] = (string) Str::uuid();
        $values = ['uuid' => $eggs[$name], 'name' => $name, 'tags' => json_encode($tags)];
        foreach (Schema::getColumns('eggs') as $column) {
            if (!$column['nullable'] && $column['default'] === null && !$column['auto_increment'] && !isset($values[$column['name']])) {
                $values[$column['name']] = str_contains($column['type'], 'char') || str_contains($column['type'], 'text') ? '[]' : 0;
            }
        }
        DB::table('eggs')->insert($values);
    }
    $choose = function (array $choice) use ($form, $settings) {
        $schema = $form();
        $schema->fill(['eggs' => $choice, 'curseforge_key' => '']);
        $settings->saveSettings($schema->getState());
    };
    $refuses = function (array $choice) use ($choose) {
        try {
            $choose($choice);
        } catch (Illuminate\Validation\ValidationException) {
            return true;
        }

        return false;
    };
    $switch = function (bool $on) use ($form, $settings) {
        $schema = $form();
        $schema->fill(['images' => $on]);
        $settings->saveSettings($schema->getState());
    };
    $switch(true);
    check($stored()['MM_ITEM_IMAGES'] === 'true', 'pictures switched on');
    $switch(false);
    check($stored()['MM_ITEM_IMAGES'] === 'false' && $settings->getSettingsFormData()['images'] === false, 'pictures switched off');
    $options = $form()->getFlatFields(withHidden: true)['eggs.paper']->getOptions();
    check(isset($options[$eggs['Paper A']], $options[$eggs['Forge']]) && !isset($options[$eggs['Rust']]), 'only minecraft eggs offered');
    $choose(['paper' => [$eggs['Paper A'], $eggs['Paper B']], 'forge' => [$eggs['Forge']]]);
    check($stored()['MM_PAPER_EGGS'] === $eggs['Paper A'].','.$eggs['Paper B'] && $stored()['MM_FORGE_EGG'] === $eggs['Forge'] && $stored()['MM_QUILT_EGG'] === '', 'eggs saved');
    $choose(['misc' => [$eggs['Paper B']], 'paper' => []]);
    check($stored()['MM_MISC_EGGS'] === $eggs['Paper B'] && $refuses(['misc' => [$eggs['Forge']], 'forge' => [$eggs['Forge']]]), 'other eggs saved');
    $choose(['spigot' => [$eggs['Paper A']], 'misc' => []]);
    check($stored()['MM_SPIGOT_EGG'] === $eggs['Paper A'], 'Spigot egg saved');
    check($refuses(['paper' => [$eggs['Paper A']], 'forge' => [$eggs['Paper A']]]), 'one egg for two kinds of software refused');
    check($refuses(['paper' => [$eggs['Rust']]]) && $refuses(['paper' => ["x\nAPP_KEY=y"]]), 'other values refused');
    $eggsBefore = config('minecraft-manager.eggs');
    config(['minecraft-manager.eggs' => ['paper' => [$eggs['Paper B'], 'deleted-egg'], 'forge' => []]]);
    check($settings->getSettingsFormData()['eggs'] === ['paper' => [$eggs['Paper B']], 'forge' => []], 'form shows the current eggs');
    config(['minecraft-manager.eggs' => $eggsBefore]);
    App\Helpers\ProcessEnv::capture(['MM_PAPER_EGGS' => 'x']);
    $before = $stored()['MM_PAPER_EGGS'];
    $choose(['paper' => [$eggs['Paper B']], 'forge' => []]);
    check($stored()['MM_PAPER_EGGS'] === $before && $stored()['MM_FORGE_EGG'] === '', 'a fixed value stays, the others can be changed');
    App\Helpers\ProcessEnv::capture([]);
    DB::table('eggs')->whereIn('uuid', $eggs)->delete();
    $envBefore === null ? unlink($envFile) : file_put_contents($envFile, $envBefore);
    require __DIR__.'/apply.php';
    require __DIR__.'/items.php';
    echo "Panel smoke OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n".substr($e->getTraceAsString(), 0, 900)."\n");
    exit(1);
}
