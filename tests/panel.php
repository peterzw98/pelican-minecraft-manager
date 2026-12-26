<?php

// Execute only inside the disposable Panel container from tests/panel.sh.
use App\Models\{Egg, Node, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use MinecraftManager\Filament\Server\Pages\{GameSettings, Modpacks, Mods, Players, Plugins, Software};
use Livewire\Livewire;
use MinecraftManager\Modrinth;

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
    check(array_keys($found['items']) === ['abc12345'], 'filtered search');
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

    // The plan holds download URLs and hashes, so the browser must not be able to replace it.
    try {
        Livewire::test(Plugins::class)->set('proposal', ['after' => []]);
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
    check(Plugins::canAccess() && !Mods::canAccess() && !Modpacks::canAccess(), 'paper shows plugins only');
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

    auth()->setUser((new User)->forceFill(['id'=>74]));
    try {
        (new Plugins)->mount();
        throw new LogicException('Expected access denial');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        check($exception->getStatusCode() === 403, 'foreign user refused');
    }
    echo "Panel smoke OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n".substr($e->getTraceAsString(), 0, 900)."\n");
    exit(1);
}
