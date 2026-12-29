<?php

use MinecraftManager\Paper;

require_once __DIR__.'/../src/Problem.php';
require_once __DIR__.'/../src/LoaderProfiles.php';
require_once __DIR__.'/../src/Paper.php';

function check(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
    echo "OK $test\n";
}

$versions = json_decode(file_get_contents(__DIR__.'/versions.json'), true, flags: JSON_THROW_ON_ERROR);
check(count($versions) === 3, 'fixtures');
check(Paper::release(array_reverse($versions), 'abc12345', '1.21.4')['id'] === 'correct1', 'single matching release');
check(Paper::release(array_slice($versions, 1), 'abc12345', '1.21.4') === null, 'no mixed metadata');
check(Paper::release($versions, 'other', '1.21.4') === null, 'project isolation');
foreach (['files' => [], 'version_type' => 'beta', 'loaders' => 'paper', 'game_versions' => null] as $key => $value) {
    check(Paper::release([[$key => $value] + $versions[0]], 'abc12345', '1.21.4') === null, $key);
}
check(!Paper::enabled([], 'egg', ['minecraft']), 'default deny');
check(!Paper::enabled(['egg'], 'egg', ['other']), 'other game');
check(Paper::enabled(['egg'], 'egg', ['minecraft']), 'approved egg');
$files = array_map(fn ($name) => ['name'=>$name, 'file'=>true, 'symlink'=>false],
    ['b.jar', 'a.JAR', '../bad.jar', 'dir\\bad.jar', 'c.jar.disabled', 'config.yml']);
$files[] = ['name'=>'link.jar', 'file'=>true, 'symlink'=>true];
check(Paper::jars($files) === ['a.JAR','b.jar'], 'directory filter');

require_once __DIR__.'/../src/Java.php';
require_once __DIR__.'/../src/CurseForge.php';
require_once __DIR__.'/../src/Plan.php';
use MinecraftManager\Plan;

function rejects(callable $fn, string $test): void
{
    try {
        $fn();
    } catch (DomainException) {
        check(true, $test);
        return;
    }
    throw new RuntimeException($test);
}

$v = $versions[0];
$v['dependencies'] = json_decode(file_get_contents(__DIR__.'/dependencies.json'), true, flags: JSON_THROW_ON_ERROR);
$v['files'][0] += ['url'=>'https://cdn.modrinth.com/data/abc12345/versions/correct1/demo.jar',
    'size'=>123, 'hashes'=>['sha512'=>str_repeat('f', 128)]];
$plugin = Plan::artifact($v, '1.21.4');
check($plugin['requires'] === ['library1'=>'release1'] && $plugin['conflicts'] === ['clash003'], 'dependencies');
$bad = $v;
$bad['files'][0]['url'] = 'https://other.invalid/demo.jar';
rejects(fn () => Plan::artifact($bad, '1.21.4'), 'untrusted CDN');
$bad['files'][0]['url'] = 'https://cdn.modrinth.com/data/other123/versions/correct1/demo.jar';
rejects(fn () => Plan::artifact($bad, '1.21.4'), 'file of another project');
$bad['files'][0]['url'] = 'https://cdn.modrinth.com/data/abc12345/versions/2.6.4%2B1.19.2-forge/demo.jar';
check(Plan::artifact($bad, '1.21.4')['id'] === 'abc12345', 'older addresses contain the version number');
$bad = $v;
$bad['files'][0]['hashes'] = [];
rejects(fn () => Plan::artifact($bad, '1.21.4'), 'missing SHA-512');
$foreign = ['id'=>'cf-22', 'project_id'=>'cf-11', 'dependencies'=>[['dependency_type'=>'required', 'project_id'=>'cf-33']]] + $v;
$foreign['files'][0] = ['url'=>'https://edge.forgecdn.net/files/1/22/demo-1.0%20b.jar', 'hashes'=>['sha1'=>str_repeat('a', 40)]] + $v['files'][0];
$cf = Plan::artifact($foreign, '1.21.4');
check($cf['id'] === 'cf-11' && $cf['requires'] === ['cf-33'=>null] && Plan::filename($cf + ['title'=>'x']) === 'mm-cf-11-cf-22.jar', 'CurseForge file');
foreach (['https://cdn.modrinth.com/data/cf-11/versions/cf-22/demo.jar', 'https://edge.forgecdn.net.other.invalid/files/1/22/a.jar', 'https://edge.forgecdn.net/files/1/22/a.zip', null] as $url) {
    $bad = $foreign;
    $bad['files'][0]['url'] = $url;
    rejects(fn () => Plan::artifact($bad, '1.21.4'), 'CurseForge source refused');
}
$bad = $v;
$bad['files'][0]['hashes'] = ['sha1'=>str_repeat('a', 40)];
rejects(fn () => Plan::artifact($bad, '1.21.4'), 'SHA-1 is not enough for Modrinth');
foreach (['cf-', 'cf-0', 'cf-1/../2', 'cf-12345678901', "cf-1\n"] as $id) {
    check(!Plan::validId($id), 'invalid reference');
}
$lib = ['id'=>'library1','version'=>'release1','requires'=>[]] + $plugin;
$resolve = fn ($key) => $key === 'library1' ? $lib : $plugin;
$both = Plan::change([], 'install', 'abc12345', $resolve);
check(count($both) === 2, 'automatic dependency');
rejects(fn () => Plan::change($both, 'disable', 'library1', $resolve), 'dependency in use');
rejects(fn () => Plan::change($both, 'remove', 'library1', $resolve), 'removal blocked');
rejects(fn () => Plan::change($both, 'install', 'abc12345', $resolve), 'already installed');
rejects(fn () => Plan::change([], 'install', 'abc12345', fn () => ['requires'=>['abc12345'=>null]] + $plugin), 'cycle');
rejects(fn () => Plan::change(['clash003'=>['id'=>'clash003'] + $lib], 'install', 'abc12345', $resolve), 'conflict');
$off = Plan::change($both, 'disable', 'abc12345', $resolve);
foreach (['ghcr.io/pelican-eggs/yolks:java_21'=>21, 'ghcr.io/x/yolks:java_8'=>8, 'ghcr.io/x/yolks:java_21_graalvm'=>21, 'eclipse-temurin:25-jre'=>25, 'own:latest'=>null] as $image=>$java) {
    check(MinecraftManager\Java::version($image) === $java, "Java of $image");
}
check(Plan::filename($off['abc12345']) === 'mm-abc12345-correct1.jar.disabled', 'disabled path');
check(Plan::change($off, 'enable', 'abc12345', $resolve) === $both, 'reactivation');
check(Plan::change($both, 'remove', 'abc12345', $resolve) === ['library1'=>$lib], 'library retained');
$api = ['id'=>'library1', 'version'=>'release1', 'title'=>'Fabric API', 'url'=>'https://cdn.modrinth.com/data/library1/versions/release1/fabric-api-0.1.jar', 'requires'=>[], 'conflicts'=>[]] + $plugin;
$twin = ['id'=>'cf-33', 'version'=>'cf-44', 'title'=>'Fabric API', 'url'=>'https://edge.forgecdn.net/files/1/44/fabric-api-0.2.jar', 'conflicts'=>[], 'requires'=>[]] + $cf;
$other = fn ($key) => $key === 'cf-33' ? $twin : $cf + ['title'=>'Demo'];
$mixed = Plan::change(['library1'=>$api], 'install', 'cf-11', $other);
check(array_keys($mixed) === ['library1', 'cf-11'] && $mixed['cf-11']['requires'] === ['library1'=>null], 'library from the other catalog is reused');
rejects(fn () => Plan::change($mixed, 'remove', 'library1', $other), 'reused library in use');
rejects(fn () => Plan::change(['library1'=>$api], 'install', 'cf-33', $other), 'same mod from both catalogs');
check(array_keys(Plan::change([], 'install', 'cf-11', $other)) === ['cf-11', 'cf-33'], 'library from the same catalog');
$strict = fn ($key, $pin, $library) => $library ? throw new MinecraftManager\Problem('no_release') : $other($key, $pin);
check(Plan::change(['library1'=>$api], 'install', 'cf-11', $strict, fn () => $api['title']) === $mixed, 'an installed library counts even without a release of its own');
try {
    Plan::change([], 'install', 'cf-11', $strict, fn () => 'Balm');
    throw new LogicException('Expected a missing library');
} catch (MinecraftManager\Problem $problem) {
    check($problem->data() === ['key'=>'dependency_failed', 'replace'=>['name'=>'Balm', 'reason'=>['key'=>'no_release', 'replace'=>[]]]], 'the missing library is named');
}

foreach (['Modrinth', 'Versions', 'LoaderPack', 'Files', 'Nbt', 'Properties', 'Players', 'ItemModel', 'Worlds'] as $class) {
    require_once __DIR__."/../src/$class.php";
}
use MinecraftManager\{Files, LoaderPack, LoaderProfiles, Nbt, Players, Properties, Versions};
check(array_values(Versions::distinct(['1.21', '1.21.1', '1.21.4', '1.21.10', '26.4', '26.4.1'])) === ['1.21.4', '1.21.10', '26.4.1'], 'Purpur versions the egg would confuse');

foreach (['fabric' => 'fabric-loader', 'forge' => 'forge', 'neoforge' => 'neoforge'] as $kind => $key) {
    $index = [
        'formatVersion'=>1, 'game'=>'minecraft', 'dependencies'=>['minecraft'=>'1.20.1', $key=>'47.4.10'],
        'files'=>[[
            'path'=>'mods/demo.jar','downloads'=>['https://other.invalid/demo.jar', $plugin['url']],
            'fileSize'=>$plugin['size'],'hashes'=>['sha512'=>$plugin['hash']],
        ], ['path'=>'mods/client.jar', 'env'=>['server'=>'unsupported']], ['path'=>'shaderpacks/a.zip']],
    ];
    $entries = ['overrides/config/a.toml'=>5, 'server-overrides/config/a.toml'=>7, 'overrides/options.txt'=>9, 'overrides/world/level.dat'=>9, 'client-overrides/config/b.toml'=>9];
    $read = LoaderPack::manifest($index, $entries, $kind);
    check($read['game'] === '1.20.1' && $read['build'] === '47.4.10' && array_keys($read['files']) === ['mods/demo.jar', 'config/a.toml'], "$kind server files");
    check($read['files']['config/a.toml']['size'] === 7 && $read['files']['mods/demo.jar']['url'] === $plugin['url'], "$kind sources");
    rejects(fn () => LoaderPack::manifest(['dependencies'=>['minecraft'=>'1.20.1', 'quilt-loader'=>'1.0']] + $index, $entries, $kind), "$kind other loader");
    foreach (['mods/../server.jar', '/mods/a.jar', 'mods\\a.jar', "mods/a\n.jar"] as $path) {
        $bad = $index;
        $bad['files'][0]['path'] = $path;
        rejects(fn () => LoaderPack::manifest($bad, $entries, $kind), "$kind path refused");
    }
    $bad = $index;
    $bad['files'][0]['downloads'] = ['https://other.invalid/demo.jar'];
    rejects(fn () => LoaderPack::manifest($bad, $entries, $kind), "$kind untrusted source");
}
rejects(fn () => LoaderPack::manifest($index, $entries, 'quilt'), 'quilt refuses packs for other loaders');
check(LoaderPack::manifest(['dependencies'=>['minecraft'=>'1.20.1', 'quilt-loader'=>'0.30.0']] + $index, $entries, 'quilt')['build'] === '0.30.0', 'quilt pack');
$index = ['minecraft'=>['version'=>'1.21.1', 'modLoaders'=>[['id'=>'neoforge-21.1.268', 'primary'=>true]]]];
$entries = ['mods/a.jar'=>5, 'config/a.toml'=>7, 'start.sh'=>9, 'world/level.dat'=>9, 'libraries/x.jar'=>9];
$read = LoaderPack::serverPack($index, $entries, 'neoforge');
check($read['game'] === '1.21.1' && $read['build'] === '21.1.268' && array_keys($read['files']) === ['mods/a.jar', 'config/a.toml'], 'server pack');
$nested = array_combine(array_map(fn ($name) => "Pack 1.0/$name", array_keys($entries)), $entries) + ['__MACOSX/x'=>1];
check(LoaderPack::serverPack($index, $nested, 'neoforge')['files']['mods/a.jar'] === ['entry'=>'Pack 1.0/mods/a.jar', 'size'=>5], 'server pack in its own folder');
check(array_keys(LoaderPack::serverPack($index, ['mods/a.jar'=>5], 'neoforge')['files']) === ['mods/a.jar'], 'server pack with mods only');
rejects(fn () => LoaderPack::serverPack($index, $entries, 'forge'), 'server pack for another loader');
foreach (['14.23.5.2847' => '14.23.5.2860', '14.23.5.2860' => '14.23.5.2860', '14.23.5.2864' => '14.23.5.2864'] as $wanted => $build) {
    $classic = ['minecraft'=>['version'=>'1.12.2', 'modLoaders'=>[['id'=>"forge-$wanted", 'primary'=>true]]]];
    check(LoaderPack::serverPack($classic, $entries, 'forge')['build'] === $build, "Forge 1.12.2 pack made for $wanted");
}
check(Versions::safe('1.16.5', '36.2.0') === '36.2.0', 'other Forge versions keep their build');
rejects(fn () => LoaderPack::serverPack($index, ['config/a.toml'=>7, 'start.sh'=>9], 'neoforge'), 'server pack without mods');
rejects(fn () => LoaderPack::serverPack($index + ['files'=>array_fill(0, 200, ['projectID'=>1])], $entries, 'neoforge'), 'server pack that loads its mods itself');
rejects(fn () => LoaderPack::serverPack($index, ['mods/a.jar'=>5, 'mods/../server.jar'=>5], 'neoforge'), 'server pack path refused');
foreach (['21.1.268'=>'1.21.1', '21.0.167'=>'1.21', '20.2.88'=>'1.20.2', '26.4.0.3'=>'26.4', '26.4.1.5'=>'26.4.1'] as $build=>$game) {
    check(Versions::neoforgeGame((string) $build) === $game, "neoforge $build");
}
check(LoaderProfiles::valid('26.1') && !LoaderProfiles::valid('latest') && !LoaderProfiles::valid('1.21-rc1') && !LoaderProfiles::valid(null), 'fixed versions only');

$sets = Files::set(['folder'=>'mods', 'after'=>['abc12345'=>$plugin], 'loaderAfter'=>['archive'=>['hash'=>'x'], 'files'=>['config/a.toml'=>['entry'=>'overrides/config/a.toml']]]], 'after');
check(array_keys($sets) === ['mods/'.Plan::filename($plugin), 'config/a.toml'] && $sets['config/a.toml']['archive'] === ['hash'=>'x'], 'file set');

$text = "# comment\r\nmotd=\\u00A7aHallo\\: \\uD83D\\uDE00\nmax-players = 20\nempty=\npath=a\\\\nb";
check(Properties::parse($text) === ['motd'=>'§aHallo: 😀', 'max-players'=>'20', 'empty'=>'', 'path'=>'a\\nb'], 'properties read');
check(Properties::replace($text, []) === $text, 'properties untouched');
$values = ['motd'=>"Ä 😀 \\u0041 \\n x\ny", 'max-players'=>'5', 'new'=>'1'];
check(array_intersect_key(Properties::parse(Properties::replace($text, $values)), $values) === $values, 'properties round trip');
check(str_starts_with(Properties::replace($text, $values), "# comment\r\nmotd=\\u00C4 \\uD83D\\uDE00"), 'properties encoding');
check(substr_count(Properties::replace("motd=a\n", ['motd'=>"x\nrcon.password=y"]), "\n") === 1, 'no additional setting through a line break');

$tag = fn (int $type, string $name, string $value) => chr($type).pack('n', strlen($name)).$name.$value;
$string = fn (string $value) => pack('n', strlen($value)).$value;
$item = fn (int $slot, string $id) => $tag(1, 'Slot', chr($slot & 255)).$tag(8, 'id', $string($id)).$tag(3, 'count', pack('N', 3))."\0";
$nbt = "\x0a\0\0".$tag(5, 'Health', pack('G', 15.5)).$tag(3, 'XpLevel', pack('N', 7)).$tag(4, 'Seed', pack('J', -5))
    .$tag(9, 'Pos', "\x06".pack('N', 3).pack('E', -1.5).pack('E', 64).pack('E', 2)).$tag(12, 'Skip', pack('N', 1).str_repeat("\0", 8))
    .$tag(9, 'Inventory', "\x0a".pack('N', 3).$item(0, 'minecraft:stone').$item(-106, 'minecraft:shield').$item(103, 'mod:hat'))
    .$tag(10, 'equipment', $tag(10, 'feet', $tag(8, 'id', $string('minecraft:boots'))."\0")."\0")."\0";
$read = Nbt::read(gzencode($nbt));
check($read['Seed'] === -5 && $read === Nbt::read($nbt), 'binary data');
$player = Players::describe($read);
check($player['health'] === 15.5 && $player['position'] === [-2, 64, 2] && $player['level'] === 7, 'player values');
check(array_map(count(...), $player['items']) === ['hotbar'=>1, 'armor'=>2, 'offhand'=>1] && array_column($player['items']['armor'], 'slot') === [103, 'feet'], 'player items');
foreach (['truncated'=>substr($nbt, 0, -9), 'negative length'=>"\x0a\0\0\x07\0\1a\xff\xff\xff\xff", 'nesting'=>"\x0a\0\0".str_repeat("\x0a\0\0", 200)] as $name=>$broken) {
    try {
        Nbt::read($broken);
        throw new LogicException($name);
    } catch (RuntimeException) {
        check(true, "binary data $name");
    }
}
$id = '069a79f4-44e9-4726-a5be-fca90e38aaf5';
$merged = Players::merge(['usercache.json'=>[['uuid'=>$id, 'name'=>'Notch'], ['uuid'=>'bad', 'name'=>'x']], 'ops.json'=>[['uuid'=>$id, 'name'=>'Notch']]], [$id=>'2026-01-01', '../x'=>'2026']);
check(count($merged) === 1 && $merged[$id]['operator'] && !$merged[$id]['banned'] && $merged[$id]['name'] === 'Notch' && $merged[$id]['saved'] === '2026-01-01', 'player lists');
rejects(fn () => Players::command('op', "Notch\nstop"), 'no second command through a name');
check(Players::command('ban', 'Notch', "be\nstop §c") === 'ban Notch be stop §c', 'no second command through a reason');
check(Players::online(['x', '[12:00:00 INFO]: There are 2 of a max of 20 players online: Notch, jeb_']) === ['Notch', 'jeb_']
    && Players::online(['There are 0 of a max of 20 players online: ']) === [] && Players::online(['no']) === null, 'online list');
check(Players::online(['[12:00:00] [Server thread/INFO] [minecraft/DedicatedServer]: There are 1 of a max of 5 players online: jeb_',
    '[12:00:01] [Server thread/INFO]: <Notch> There are 0 of a max of 5 players online: Fake']) === ['jeb_'], 'chat does not change the online list');

foreach (['LuckPerms-Bukkit-5.4.137.jar'=>'LuckPerms', 'worldedit-bukkit-7.3.0.jar'=>'WorldEdit', 'ViaVersion-5.jar'=>'ViaVersion',
    'EssentialsX.jar'=>'EssentialsX', 'lithium-fabric-mc1.21.1-0.15.3.jar'=>'Lithium', 'Chunky-1.4.40.jar'=>'Chunky'] as $jar=>$title) {
    check(Paper::duplicate(['other.jar', $jar], [$title]) === $jar, "own copy of $title found");
}
check(Paper::duplicate(['ViaVersionStatus-1.0.jar', 'EssentialsXChat-2.20.jar'], ['ViaVersion', 'EssentialsX']) === null, 'similar names are no duplicates');

$modded = ['loaders'=>['forge']] + $v;
check(Plan::artifact($modded, '1.21.4', 'forge')['id'] === 'abc12345', 'forge release');
rejects(fn () => Plan::artifact($modded, '1.21.4'), 'forge mod refused on paper');
rejects(fn () => Plan::artifact($v, '1.21.4', 'forge'), 'paper plugin refused on forge');
check(LoaderPack::projects(['files'=>['mods/a.jar'=>['url'=>$plugin['url']], 'config/a.toml'=>['data'=>'x']], 'projects'=>['cf-7']]) === ['cf-7', 'abc12345'] && LoaderPack::projects(null) === [], 'pack projects');

$newer = ['version'=>'correct2'] + $plugin;
check(Plan::present([Plan::filename($plugin), Plan::filename($lib), 'own.jar'], $both, []) === $both, 'unchanged folder');
check(Plan::present([Plan::filename($lib)], $both, [$plugin]) === ['library1'=>$lib], 'deleted file leaves the inventory');
check(Plan::present([Plan::filename($plugin)], ['abc12345'=>$newer], [$newer, $plugin]) === ['abc12345'=>$plugin], 'restored older version');
check(Plan::present([Plan::filename($off['abc12345'])], ['abc12345'=>$plugin], []) === ['abc12345'=>$off['abc12345']], 'disabled by hand');
$pack = ['version'=>'v2', 'files'=>['mods/a.jar'=>[], 'mods/b.jar'=>[], 'config/x.toml'=>[]]];
check(LoaderPack::present(['a.jar', 'b.jar'], $pack, []) === $pack, 'pack present');
check(LoaderPack::present(['own.jar'], $pack, [$pack]) === null, 'pack gone after restore');
check(LoaderPack::present(['a.jar'], $pack, [$pack]) === $pack, 'partly missing pack stays');
check(LoaderPack::present(['old.jar'], $pack, [$pack, $old = ['version'=>'v1', 'files'=>['mods/old.jar'=>[]]]]) === $old, 'restored older pack');

$languages = array_map(fn ($code) => (require __DIR__."/../lang/$code/strings.php") + ['errors'=>require __DIR__."/../lang/$code/errors.php"], ['de', 'en']);
$flatten = function (array $strings, string $prefix = '') use (&$flatten): array {
    $flat = [];
    foreach ($strings as $key => $value) {
        $flat += is_array($value) ? $flatten($value, "$prefix$key.") : [$prefix.$key => $value];
    }
    return $flat;
};
[$german, $english] = array_map($flatten, $languages);
check(array_keys($german) === array_keys($english), 'translations have the same keys');
foreach ($german as $key => $text) {
    preg_match_all('/:[a-z]+/', $text, $expected);
    preg_match_all('/:[a-z]+/', $english[$key], $actual);
    sort($expected[0]);
    sort($actual[0]);
    if ($expected[0] !== $actual[0]) {
        throw new RuntimeException("placeholders $key");
    }
}
preg_match_all("/new Problem\\((?:[^,()']*\\? )?'([a-z_]+)'(?: : '([a-z_]+)')?/", implode(array_map(file_get_contents(...), glob(__DIR__.'/../src/*.php'))), $used);
$used = array_filter([...$used[1], ...$used[2]]);
check(count($used) > 60 && !array_diff($used, array_keys($languages[0]['errors'])) && !array_diff(array_keys($languages[0]['errors']), $used), 'every refusal has a text and every text is used');
foreach (['world', 'My World 2', 'a.b'] as $name) {
    check(MinecraftManager\Worlds::validName($name), "world name $name");
}
foreach (['', '../x', 'a/b', '.hidden', 'plugins', 'Mods', 'a.', "a\nb", 'wält', str_repeat('a', 61)] as $name) {
    check(!MinecraftManager\Worlds::validName($name), 'world name refused');
}
$archive = function (array $names, int $mode = 0100644, string $comment = ''): string {
    $path = tempnam(sys_get_temp_dir(), 'mm-zip-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($names as $name) {
        $zip->addFromString($name, 'x');
        $zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16);
    }
    $zip->setArchiveComment($comment);
    $zip->close();
    $data = file_get_contents($path);
    unlink($path);

    return $data;
};
$safe = fn (string $data) => MinecraftManager\Worlds::safe($data, strlen($data));
check($safe($archive(['w/level.dat', 'w/a..b/c.mca'])) && $safe($archive(['level.dat'], comment: 'Welt')), 'ordinary world archive');
foreach (['../server.properties', 'w/../../x', '/etc/x', '..', 'w\\..\\x'] as $name) {
    check(!$safe($archive(['level.dat', $name])), "archive entry $name");
}
check(!$safe($archive(['link'], 0120777)), 'symbolic link in archive');
$good = $archive(['level.dat']);
check(!$safe($good.'x') && !$safe('x'.$good) && !$safe(substr($good, 0, -1)) && !$safe(''), 'damaged or padded archive');
// Zip and tar at once: the first tar header is named like the start of a zip file.
$header = str_pad("PK\x03\x04", 100, "\0").sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", 0644, 0, 0, 0, 0).'        0'.str_repeat("\0", 355);
$header = substr_replace($header, sprintf("%06o\0 ", array_sum(unpack('C*', $header))), 148, 8);
check(strlen($header) === 512 && MinecraftManager\Worlds::tar($header) && !MinecraftManager\Worlds::tar(substr($good, 0, 512))
    && !MinecraftManager\Worlds::tar(str_pad($good, 512, "\0")), 'archive that is zip and tar at once');
check(MinecraftManager\Download::algorithm(str_repeat('a', 64)) === 'sha256' && Plan::validId('hg-31') && !Plan::validId('hg-0'), 'Hangar ids and checksums');
$visits = Players::sessions([
    ['2026-12-26', "[23:50:01] [Server thread/INFO]: Notch joined the game\n[23:51:00] [Server thread/INFO]: Stopping server\n"],
    ['2026-12-27', "[08:00:01] [Server thread/INFO]: Notch joined the game\r\n[08:01:00] [Server thread/INFO]: <jeb_> Notch left the game\n[08:02:00] [Server thread/INFO]: Notch2 left the game\n"
        ."[08:03:00] [Server thread/INFO]: [jeb_: Notch left the game]\n[08:10:59] [Server thread/INFO]: Notch left the game\n"
        ."[27Dec2026 09:00:00.123] [Server thread/INFO] [net.minecraft.server.MinecraftServer/]: Notch joined the game\n"],
], 'Notch');
check($visits === [['date'=>'2026-12-27', 'joined'=>'09:00', 'left'=>null], ['date'=>'2026-12-27', 'joined'=>'08:00', 'left'=>'08:10'],
    ['date'=>'2026-12-26', 'joined'=>'23:50', 'left'=>null]], 'visits from the log');
$skin = function (int $width, int $height): string {
    $image = imagecreatetruecolor($width, $height);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagefilledrectangle($image, 8, 8, 15, 15, 0x00ff00);
    ob_start();
    imagepng($image);

    return ob_get_clean();
};
$face = imagecreatefromstring(base64_decode(substr(Players::head($skin(64, 64)), 22)));
check(imagesx($face) === 32 && (imagecolorat($face, 16, 16) & 0xffffff) === 0x00ff00, 'head from a skin');
$body = imagecreatefromstring(Players::body($skin(64, 64)));
check(imagesx($body) === 16 && imagesy($body) === 32 && (imagecolorat($body, 8, 4) & 0xffffff) === 0x00ff00 && Players::body($skin(4096, 64)) === null, 'player figure from a skin');
$pixel = function (int $width, int $height, int ...$colors) {
    $image = imagecreatetruecolor($width, $height);
    foreach ($colors as $row => $color) {
        imagefilledrectangle($image, 0, $row * $width, $width - 1, ($row + 1) * $width - 1, $color);
    }
    ob_start();
    imagepng($image);

    return ob_get_clean();
};
$cube = ['elements'=>[['from'=>[0, 0, 0], 'to'=>[16, 16, 16], 'faces'=>array_fill_keys(['up', 'down', 'north', 'south', 'west', 'east'], ['texture'=>'#all', 'tintindex'=>0])]],
    'display'=>['gui'=>['rotation'=>[30, 225, 0], 'scale'=>[.625, .625, .625]]]];
$assets = [
    'mod/models/item/gem.json'=>['parent'=>'item/generated', 'textures'=>['layer0'=>'mod:item/gem']], 'mod/textures/item/gem.png'=>$pixel(16, 32, 0xff0000, 0x0000ff),
    'minecraft/models/block/cube.json'=>$cube, 'mod/models/item/ore.json'=>['parent'=>'minecraft:block/cube', 'textures'=>['all'=>'other', 'other'=>'mod:item/gem']],
    'mod/items/bow.json'=>['model'=>['type'=>'minecraft:condition', 'on_true'=>[], 'on_false'=>['type'=>'range_dispatch', 'entries'=>[], 'fallback'=>['type'=>'model', 'model'=>'mod:item/gem', 'tints'=>[['type'=>'constant', 'value'=>-16711936]]]]]],
    'minecraft/models/item/trapped_chest.json'=>['parent'=>'builtin/entity', 'display'=>$cube['display']], 'minecraft/textures/entity/chest/trapped.png'=>$pixel(64, 64, 0x884400),
    'mod/items/crate.json'=>['model'=>['type'=>'minecraft:special', 'base'=>'minecraft:item/trapped_chest', 'model'=>['type'=>'minecraft:shulker_box', 'texture'=>'mod:crate']]], 'mod/textures/entity/shulker/crate.png'=>$pixel(64, 64, 0x3300ff),
    'minecraft/models/item/shield.json'=>['parent'=>'builtin/entity'], 'minecraft/textures/entity/shield_base_nopattern.png'=>$pixel(64, 64, 0x112233),
    'minecraft/models/item/red_banner.json'=>['parent'=>'builtin/entity'], 'minecraft/textures/entity/banner_base.png'=>$pixel(64, 64, 0xffffff),
    'mod/items/pair.json'=>['model'=>['type'=>'composite', 'models'=>[['type'=>'model', 'model'=>'mod:item/half'], ['type'=>'model', 'model'=>'mod:item/other', 'transformation'=>['translation'=>[.5, 0, 0]]]]]],
    'mod/models/item/half.json'=>['elements'=>[['from'=>[0, 0, 0], 'to'=>[8, 16, 16], 'faces'=>['south'=>['texture'=>'#a']]]], 'textures'=>['a'=>'mod:item/gem']],
    'mod/models/item/other.json'=>['parent'=>'mod:item/half', 'textures'=>['a'=>'mod:item/blue']], 'mod/textures/item/blue.png'=>$pixel(16, 16, 0x0000ff),
    'mod/items/lens.json'=>['model'=>['type'=>'select', 'cases'=>[['when'=>['gui', 'fixed'], 'model'=>['type'=>'model', 'model'=>'mod:item/gem']]], 'fallback'=>['type'=>'model', 'model'=>'mod:item/other']]],
    'mod/models/item/loop.json'=>['parent'=>'mod:item/loop'], 'mod/models/item/out.json'=>['parent'=>'item/generated', 'textures'=>['layer0'=>'mod:../../secret']],
    'mod/models/item/huge.json'=>['parent'=>'item/generated', 'textures'=>['layer0'=>'mod:item/huge']], 'mod/textures/item/huge.png'=>$pixel(2048, 1),
    'mod/models/item/slow.json'=>['elements'=>array_fill(0, 500, ['from'=>[-99, -99, 0], 'to'=>[99, 99, 1]] + $cube['elements'][0]), 'textures'=>['all'=>'mod:item/gem']],
    'mod/models/item/broken.json'=>['elements'=>[['from'=>'x', 'faces'=>['up'=>['texture'=>[]]]]]],
];
$asked = [];
$items = new MinecraftManager\ItemModel(function (string $path) use ($assets, &$asked) {
    $asked[] = $path;
    $file = $assets[substr($path, 7)] ?? null;

    return is_array($file) ? json_encode($file) : $file;
});
$at = fn (?string $png, int $x, int $y) => imagecolorat(imagecreatefromstring((string) $png), $x, $y);
check($at($items->draw('mod:gem'), 32, 60) === 0xff0000, 'flat item shows the first picture of an animation');
$ore = $items->draw('mod:ore');
check($at($ore, 32, 14) >> 16 === 255 && $at($ore, 18, 40) >> 16 < 210 && $at($ore, 18, 40) !== $at($ore, 46, 40) && $at($ore, 1, 1) >> 24 === 127, 'block with three visible sides');
check($at($items->draw('minecraft:trapped_chest'), 32, 40) >> 16 > 0x40 && $at($items->draw('mod:crate'), 32, 14) >> 8 === 0x3300, 'chests and shulker boxes without a model');
check($items->draw('minecraft:shield') !== null && ($at($items->draw('minecraft:red_banner'), 32, 30) & 0xff) < 0x40 && $items->draw('minecraft:dragon_head') === null, 'shield and a banner in its color');
$pair = $items->draw('mod:pair');
check($at($pair, 16, 32) >> 16 > 0xc0 && ($at($pair, 48, 32) & 0xff) > 0xc0, 'item of two models with their own textures');
check($at($items->draw('mod:lens'), 32, 32) === 0xff0000, 'variant for the inventory');
foreach ([
    ['type'=>'special', 'base'=>['x'], 'model'=>['type'=>'chest', 'texture'=>['x']]], ['type'=>'special', 'base'=>'mod:item/gem', 'model'=>'x'], ['type'=>'special', 'model'=>['type'=>['x']]],
    ['type'=>'special', 'model'=>['type'=>'head', 'kind'=>['x']]], ['type'=>'special', 'model'=>['type'=>'banner', 'color'=>['x']]], ['type'=>'composite', 'models'=>'x'], ['type'=>'composite', 'models'=>['x', 1]],
    ['type'=>'composite', 'models'=>[['type'=>'model', 'model'=>'mod:item/half', 'transformation'=>['translation'=>['x', [], 1]]], ['type'=>'model', 'model'=>'mod:item/half', 'transformation'=>'x']]], ['type'=>'select', 'cases'=>'x'], ['type'=>'select', 'cases'=>['x']],
] as $broken) {
    $files['assets/mod/items/broken.json'] = json_encode(['model'=>$broken]);
    try { (new MinecraftManager\ItemModel(fn ($path) => $files[$path] ?? null))->draw('mod:broken'); $fine = true; } catch (Throwable $error) { $fine = $error->getMessage(); }
    check($fine === true, 'broken description of an item: '.json_encode($broken).' '.$fine);
}
check($items->exists('mod:bow') && ($at($items->draw('mod:bow'), 32, 32) & 0xffffff) === 0, 'plain variant of an item file and its color');
check(!$items->exists('mod:none') && $items->draw('mod:none') === null && $items->draw('mod:loop') === null && $items->draw('mod:huge') === null && $items->draw('mod:broken') === null, 'no picture instead of an error');
$start = microtime(true);
check($items->draw('mod:slow') === null && microtime(true) - $start < 5, 'work for one item is limited');
check($items->draw('mod:out') === null && $items->draw('../x:y') === null && !array_filter($asked, fn ($path) => str_contains($path, '..')), 'only valid names are read');
check(Players::head($skin(4096, 64)) === null && Players::head('') === null && Players::head('<svg/>') === null, 'no head from other files');
$block = str_pad(str_pad("PK\x03\x04", 300, "\0")."\x80\x80\x80\xDE", 512, "\0");
check(MinecraftManager\Worlds::tar($block) && MinecraftManager\Worlds::tar(substr_replace($block, '0', 148, 1)), 'tar with an empty checksum');
check(!MinecraftManager\Worlds::tar(str_pad("PK\x03\x04", 512, "\0")), 'plain zip is no tar');

[$manifest, $update] = array_map(fn ($file) => json_decode(file_get_contents(dirname(__DIR__)."/$file.json"), true), ['plugin', 'update']);
check($update['*']['version'] === $manifest['version'], 'the update button offers this version');

// Spigot runs plugins made for Bukkit, but not those that only name Paper
$plugin = fn (string ...$loaders) => ['project_id'=>'abc12345', 'version_type'=>'release', 'game_versions'=>['1.21.4'], 'loaders'=>$loaders, 'files'=>[['primary'=>true, 'filename'=>'a.jar']]];
check(Paper::release([$plugin('bukkit')], 'abc12345', '1.21.4', 'spigot') !== null && Paper::release([$plugin('paper', 'spigot')], 'abc12345', '1.21.4', 'spigot') !== null, 'plugins for Spigot and Bukkit');
check(Paper::release([$plugin('paper', 'folia')], 'abc12345', '1.21.4', 'spigot') === null && Paper::release([$plugin('spigot')], 'abc12345', '1.21.4') === null, 'plugins only for Paper refused on Spigot');

// Status query of the game
$text = json_encode(['version'=>['name'=>'x'], 'players'=>['max'=>20, 'online'=>3, 'sample'=>[['name'=>'Notch', 'id'=>'069A79F4-44E9-4726-A5BE-FCA90E38AAF5'],
    ['name'=>'§aBuy now', 'id'=>'00000000-0000-0000-0000-000000000000'], 'x']], 'description'=>str_repeat('a', 300)]);
$number = fn (int $value) => $value < 128 ? chr($value) : chr($value & 127 | 128).chr($value >> 7);
$body = "\x00".$number(strlen($text)).$text;
$answer = $number(strlen($body)).$body;
check(MinecraftManager\Ping::unpack($answer) === $text && MinecraftManager\Ping::unpack(substr($answer, 0, -1)) === null && MinecraftManager\Ping::unpack('') === null
    && MinecraftManager\Ping::unpack(str_repeat("\xFF", 20)) === null, 'only a complete answer counts');
check(MinecraftManager\Ping::read($text) === ['online'=>3, 'max'=>20, 'players'=>['069a79f4-44e9-4726-a5be-fca90e38aaf5'=>'Notch']], 'players without advertising');
check(MinecraftManager\Ping::read('{}') === null && MinecraftManager\Ping::read('[1') === null && MinecraftManager\Ping::read('{"players":7}') === null, 'unusable answers');
check(MinecraftManager\Ping::request('a', 25565) === "\x0B\x00\xFF\xFF\xFF\xFF\x0F\x01a\x63\xDD\x01\x01\x00", 'request');
$listener = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
fclose($listener);
$fake = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:'.$port.'"); echo "x"; for ($i = 0; $i < 2; $i++) { $c = stream_socket_accept($s, 5); fread($c, 99); foreach (str_split(base64_decode("'
    .base64_encode($answer).'"), 100) as $part) { fwrite($c, $part); usleep(1000); } fclose($c); }'], [1=>['pipe', 'w']], $pipes);
fread($pipes[1], 1);
check((MinecraftManager\Ping::ask('127.0.0.1', $port)['online'] ?? null) === 3, 'answer in several parts');
$pingPort = $port;
check(MinecraftManager\Ping::ask('127.0.0.1', 1, 0.3) === null, 'closed port');
