<?php

// Pictures in the inventory of a player, from the archives to the dialog. Required by panel.php after run.php, which brings $tag, $string, $item and $pixel.
use App\Models\{Egg, Node, Server, User};
use App\Repositories\Daemon\DaemonFileRepository;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Bus, Cache, DB, Http};
use Livewire\Livewire;
use MinecraftManager\ItemImages;
use MinecraftManager\Filament\Server\Pages\Players as PlayerPage;

DB::beginTransaction();
$eggsBefore = config('minecraft-manager.eggs');
cache()->flush();
Bus::fake([ItemImages::class]);
$make = fn ($model, array $values) => tap($model->forceFill(['uuid' => (string) Str::uuid()] + $values))->saveQuietly();
$boss = $make(new User, ['username' => 'items-owner', 'email' => 'items@example.test', 'password' => 'x']);
$node = $make(new Node, ['name' => 'n', 'fqdn' => 'node.test', 'scheme' => 'http', 'daemon_token_id' => 'a', 'daemon_token' => 'b']);
$egg = $make(new Egg, ['name' => 'FTB', 'author' => 'a@example.test', 'tags' => ['minecraft'], 'docker_images' => ['Java' => 'java'], 'startup_commands' => ['Default' => 'start']]);
config(['minecraft-manager.eggs' => ['misc' => [$egg->uuid]], 'minecraft-manager.images' => false]);
$servers = array_map(fn ($name) => $make(new Server, ['uuid_short' => $name, 'name' => $name, 'description' => '', 'owner_id' => $boss->id, 'node_id' => $node->id, 'egg_id' => $egg->id, 'status' => null,
    'memory' => 0, 'swap' => 0, 'disk' => 0, 'io' => 500, 'cpu' => 0, 'startup' => 'x', 'image' => 'x', 'database_limit' => 0, 'allocation_limit' => 0, 'backup_limit' => 0]), ['itemtest', 'othertst']);

$archive = function (array $files): string {
    $zip = new ZipArchive;
    $zip->open($path = tempnam(sys_get_temp_dir(), 'items'), ZipArchive::OVERWRITE);
    foreach ($files as $name => $data) {
        $zip->addFromString("assets/$name", is_array($data) ? json_encode($data) : $data);
    }
    $zip->close();

    return tap(file_get_contents($path), fn () => unlink($path));
};
$flat = fn (string $texture) => ['parent' => 'item/generated', 'textures' => ['layer0' => $texture]];
$client = $archive(['minecraft/models/item/stone.json' => $flat('item/stone'), 'minecraft/textures/item/stone.png' => $pixel(16, 16, 0x808080), 'minecraft/lang/en_us.json' => ['block.minecraft.stone' => 'Stone'],
    'minecraft/textures/gui/sprites/hud/heart/full.png' => $pixel(9, 9, 0xff0000)]);
$jars = [
    // Its name gives nothing away, and it tries to replace a picture of the game.
    'xyz.jar' => $archive(['gems/models/item/ruby.json' => $flat('gems:item/ruby'), 'gems/textures/item/ruby.png' => $pixel(16, 16, 0xff0000), 'gems/lang/en_us.json' => ['item.gems.ruby' => '<b>Ruby</b>', 'item.gems.staff' => 'Staff'],
        'minecraft/textures/item/stone.png' => $pixel(16, 16, 0x00ff00), 'minecraft/models/item/fake.json' => $flat('item/stone')]),
    'aaa.jar' => 'no archive', 'other.jar' => $archive(['else/lang/en_us.json' => []]),
];
$level = "\x0a\0\0".$tag(10, 'Data', $tag(10, 'Version', $tag(8, 'Name', $string('1.21.1'))."\0")."\0")."\0";
$notch = '069a79f4-44e9-4726-a5be-fca90e38aaf5';
$stacks = [$item(0, 'minecraft:stone'), $item(1, 'gems:ruby'), $item(9, 'gems:staff'), $item(10, 'none:thing'), $item(11, '"><script>x'), $item(35, 'minecraft:fake')];
$saved = "\x0a\0\0".$tag(5, 'Health', pack('G', 7)).$tag(3, 'XpLevel', pack('N', 11)).$tag(9, 'Inventory', "\x0a".pack('N', count($stacks)).implode('', $stacks))."\0";
$files = new class extends DaemonFileRepository {
    public array $files = [];
    public int $reads = 0;
    public function getDirectory(string $path): array
    {
        $names = [];
        foreach ($this->files as $file => $data) {
            if (str_starts_with($file, rtrim($path, '/').'/')) {
                $rest = explode('/', substr($file, strlen(rtrim($path, '/')) + 1), 2);
                $names[$rest[0]] = ['name' => $rest[0], 'directory' => isset($rest[1]), 'file' => !isset($rest[1]), 'symlink' => false, 'size' => strlen($data), 'modified' => '2026-12-27T10:00:00Z'];
            }
        }

        return array_values($names);
    }
    public function getContent(string $path, ?int $notLargerThan = null): string
    {
        $this->reads += (int) str_ends_with($path, '.dat');

        return $this->files[$path] ?? throw new Illuminate\Contracts\Filesystem\FileNotFoundException;
    }
};
$files->files = ['/server.properties' => 'level-name=world', '/usercache.json' => json_encode([['uuid' => $notch, 'name' => 'Notch']]), '/world/level.dat' => gzencode($level),
    "/world/playerdata/$notch.dat" => gzencode($saved)];
foreach ($jars as $name => $data) {
    $files->files["/mods/$name"] = $data;
}
app()->instance(DaemonFileRepository::class, $files);
Http::swap(new Factory);
Http::preventStrayRequests();
Http::fake([
    'https://piston-meta.mojang.com/mc/game/version_manifest_v2.json' => Http::response(['versions' => [['id' => '1.21.1', 'type' => 'release', 'url' => 'https://piston-meta.mojang.com/v1/1.21.1.json']]]),
    'https://piston-meta.mojang.com/v1/1.21.1.json' => Http::response(['downloads' => ['client' => ['url' => 'https://piston-data.mojang.com/client.jar', 'size' => strlen($client), 'sha1' => sha1($client)]]]),
    'https://piston-data.mojang.com/client.jar' => Http::response($client),
    'http://node.test:*/files/contents*' => function ($request) use ($jars, &$down) {
        return $down && $request['file'] === '/mods/xyz.jar' ? Http::response('', 502) : Http::response($jars[basename($request['file'])]);
    },
    'http://node.test*' => Http::response(['state' => 'offline', 'data' => []]),
    'https://sessionserver.mojang.com/*' => Http::response('', 404),
]);
auth()->setUser($boss);
Filament\Facades\Filament::setTenant($servers[0]);
$dialog = function () use ($notch) {
    // A dialog arrives as a part of the page.
    $effects = Livewire::test(PlayerPage::class)->call('mountAction', 'details', [], ['table' => true, 'recordKey' => $notch])->effects;
    $html = '';
    array_walk_recursive($effects['partials'], function ($part) use (&$html) {
        $html .= $part;
    });

    return $html;
};
$html = $dialog();
check(substr_count($html, 'mm-slot"') === 41 && str_contains($html, 'Ruby') && !str_contains($html, 'wire:poll.3s') && !str_contains($html, 'minecraft-manager::'), 'inventory without pictures');
check(preg_match('~class="mm-level"[^>]*>(?:<!--.*?-->|\s)*11~', $html) === 1 && str_contains($html, 'Level: 11'), 'level above the experience');
check(!str_contains($html, '<script>x') && str_contains($html, '&quot;&gt;&lt;script&gt;x'), 'names of items are escaped');
check(Bus::dispatched(ItemImages::class)->isEmpty() && Http::recorded(fn ($request) => preg_match('~piston|files/contents~', $request->url()))->isEmpty(), 'nothing is loaded without permission of the operator');

config(['minecraft-manager.images' => true]);
$reads = $files->reads;
check(str_contains($dialog(), 'wire:poll.3s') && str_contains($dialog(), trans('minecraft-manager::strings.players.loading_images')), 'dialog refreshes itself while pictures are missing');
check($files->reads === $reads + 1, 'the player is not read again on every refresh');
check(Bus::dispatched(ItemImages::class)->count() === 1, 'pictures are requested once');
$job = Bus::dispatched(ItemImages::class)->first();
$down = true;
$job->handle();
check(str_contains($dialog(), 'wire:poll.3s') && ItemImages::for($servers[0], ['gems:ruby', 'none:thing'])['loading'] && Bus::dispatched(ItemImages::class)->count() === 1, 'a failed transfer is not taken for a missing picture and repeated later');
$down = false;
$job = new ItemImages($job->uuid, $job->game, $job->ids);
(clone $job)->handle();
$html = $dialog();
check(!str_contains($html, 'wire:poll.3s') && !str_contains($html, '<b>Ruby') && str_contains($html, '&lt;b&gt;Ruby'), 'dialog shows the pictures and names');
$ids = ['minecraft:stone', 'gems:ruby', 'gems:staff', 'none:thing', 'minecraft:fake'];
['items' => $shown, 'parts' => $parts] = ItemImages::for($servers[0], $ids);
$color = fn (?string $image) => $image === null ? null : imagecolorat(imagecreatefromstring(base64_decode($image)), 32, 32) & 0xffffff;
check($color($shown['minecraft:stone']['image']) === 0x808080 && $shown['minecraft:fake']['image'] === null, 'a mod does not replace pictures of the game');
check($color($shown['gems:ruby']['image']) === 0xff0000 && $shown['gems:staff'] === ['name' => 'Staff', 'image' => null] && $shown['none:thing'] === ['name' => 'Thing', 'image' => null], 'mod found by its content');
check(isset($parts['heart']) && !isset($parts['food']), 'missing parts of the display do no harm');
check(ItemImages::for($servers[1], $ids)['items']['gems:ruby']['image'] === null, 'pictures of mods stay with their server');
check(count(glob(sys_get_temp_dir().'/mm-jar-*')) === 1, 'only archives with items are kept');
array_map(unlink(...), glob(sys_get_temp_dir().'/mm-jar-*'));
Cache::forget('mm:item:3:'.$servers[0]->uuid.':gems:ruby');
(function () use ($servers) {
    [$this->ids, $this->until] = [['gems:ruby'], 1];
    $this->work($servers[0]);
})->call($job);
check(Cache::get('mm:item:3:'.$servers[0]->uuid.':gems:ruby') === null, 'running out of time is not taken for a missing picture');
array_map(unlink(...), glob(sys_get_temp_dir().'/mm-*'));

config(['minecraft-manager.eggs' => $eggsBefore, 'minecraft-manager.images' => false]);
cache()->flush();
DB::rollBack();
