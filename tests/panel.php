<?php

// Execute only inside the disposable Panel container from tests/panel.sh.
use App\Models\{Egg, Node, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use MinecraftManager\Filament\Server\Pages\Minecraft;
use MinecraftManager\Modrinth;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__.'/run.php';

try {
    Filament::setCurrentPanel(Filament::getPanel('server'));
    check(in_array(Minecraft::class, Filament::getCurrentPanel()->getPages(), true), 'page registered');
    foreach ([\MinecraftManager\Filament\Server\Pages\Overview::class,
        \MinecraftManager\Filament\Server\Pages\Software::class,
        \MinecraftManager\Filament\Server\Pages\Modpacks::class] as $entry) {
        check(in_array($entry, Filament::getCurrentPanel()->getPages(), true), 'page registered '.$entry);
    }
    check(!in_array(Minecraft::class, Filament::getPanel('admin')->getPages(), true), 'admin unchanged');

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
    check(!Minecraft::canAccess(), 'unapproved tenant');
    config(['minecraft-manager.paper_eggs'=>['paper-test']]);
    check(Minecraft::canAccess(), 'owner');
    auth()->setUser((new User)->forceFill(['id'=>72]));
    check(!Minecraft::canAccess(), 'foreign user');
    $server->setRelation('subusers', collect([(object)['user_id'=>72, 'permissions'=>[]]]));
    check(!Minecraft::canAccess(), 'subuser without file.read');
    $server->setRelation('subusers', collect([(object)['user_id'=>73, 'permissions'=>['file.read']]]));
    auth()->setUser((new User)->forceFill(['id'=>73]));
    check(Minecraft::canAccess(), 'subuser with file.read');
    auth()->setUser($owner);
    $server->node->maintenance_mode = true;
    check(!Minecraft::canAccess(), 'maintenance');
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
    check(!MinecraftManager\Operations::permitted($server, $owner), 'lab opt-in required');
    config(['minecraft-manager.lab_server'=>'server-a', 'queue.default'=>'database']);
    check(MinecraftManager\Operations::permitted($server, $owner), 'lab owner allowed');
    check(!MinecraftManager\Operations::permitted($server, (new User)->forceFill(['id'=>73])), 'lab owner only');
    Http::fake([
        'https://api.modrinth.com/v2/projects*' => Http::response([
            ['id'=>'abc12345','server_side'=>'required'], ['id'=>'unknown1','server_side'=>'unknown'],
        ]),
        'https://api.modrinth.com/v2/search*' => Http::sequence()->push(['hits'=>[$hit, ['project_id'=>'unknown1'] + $hit, ['server_side'=>'unsupported'] + $hit]])->push([], 429, ["Retry-After"=>"75"]),
        'https://api.modrinth.com/v2/project/abc12345/version*' => Http::response($versions),
    ]);
    $page = new Minecraft;
    $page->query = 'Demo';
    $page->search(new Modrinth);
    check(count($page->searchResult['items']) === 1, 'filtered search');
    $page->search(new Modrinth);
    check(count(Http::recorded()) === 3, 'cached requests');
    $data = (new ReflectionMethod($page, 'getViewData'))->invoke($page);
    view()->share("errors", new Illuminate\Support\ViewErrorBag());
    $data['proposal'] = null;
    $html = view('minecraft-manager::overview', $data)->render();
    check(str_contains($html, 'demo.jar') && str_contains($html, 'Demo') && str_contains($html, '&lt;script&gt;'), 'render and escape');
    $mounted = Livewire\Livewire::mount(Minecraft::class);
    check(str_contains($mounted, 'demo.jar') && str_contains($mounted, 'Testbetrieb'), "Livewire mount");

    foreach (['other', 'another'] as $term) {
        try {
            (new Modrinth)->search($term, '1.21.4');
            throw new LogicException('Expected provider refusal');
        } catch (RuntimeException $exception) {
            check(in_array($exception->getMessage(), ['Catalog unavailable', 'Request limit'], true), 'provider cooldown');
        }
    }
    auth()->setUser((new User)->forceFill(['id'=>74]));
    try {
        $page->search(new Modrinth);
        throw new LogicException('Expected access denial');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $exception) {
        check($exception->getStatusCode() === 403, 'permission rechecked before action');
    }
    auth()->setUser($owner);
    check(str_contains(Livewire\Livewire::mount(\MinecraftManager\Filament\Server\Pages\Overview::class), 'Pluginverwaltung'), 'dashboard links');
    check(str_contains(Livewire\Livewire::mount(\MinecraftManager\Filament\Server\Pages\Modpacks::class), 'Pack prüfen'), 'modpack form rendered');
    echo "Panel smoke OK\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n".$e->getFile().':'.$e->getLine()."\n".substr($e->getTraceAsString(), 0, 900)."\n");
    exit(1);
}
