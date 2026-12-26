<?php

use MinecraftManager\Paper;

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
check(Paper::version(['PROJECT'=>'paper', 'MINECRAFT_VERSION'=>'26.1']) === '26.1', 'numeric MC');
check(Paper::version(['PROJECT'=>'paper', 'MINECRAFT_VERSION'=>'latest']) === null, 'floating MC');
check(Paper::version(['PROJECT'=>'other', 'MINECRAFT_VERSION'=>'1.21.4']) === null, 'wrong project');
$files = array_map(fn ($name) => ['name'=>$name, 'file'=>true, 'symlink'=>false],
    ['b.jar', 'a.JAR', '../bad.jar', 'dir\\bad.jar', 'c.jar.disabled', 'config.yml']);
$files[] = ['name'=>'link.jar', 'file'=>true, 'symlink'=>true];
check(Paper::jars($files) === ['a.JAR','b.jar'], 'directory filter');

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
$bad = $v;
$bad['files'][0]['hashes'] = [];
rejects(fn () => Plan::artifact($bad, '1.21.4'), 'missing SHA-512');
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
check(Plan::filename($off['abc12345']) === 'mm-abc12345-correct1.jar.disabled', 'disabled path');
check(Plan::change($off, 'enable', 'abc12345', $resolve) === $both, 'reactivation');
check(Plan::change($both, 'remove', 'abc12345', $resolve) === ['library1'=>$lib], 'library retained');

require_once __DIR__.'/../src/Pack.php';
use MinecraftManager\Pack;

$packIndex = [
    'formatVersion'=>1, 'game'=>'minecraft', 'dependencies'=>['minecraft'=>'1.21.4'],
    'files'=>[[
        'path'=>'plugins/demo.jar', 'downloads'=>[$plugin['url']],
        'fileSize'=>$plugin['size'], 'hashes'=>['sha512'=>$plugin['hash']],
    ]],
];
check(Pack::index($packIndex, '1.21.4')['abc12345']['pin'] === 'correct1', 'pack file pinned');
rejects(fn () => Pack::index(['dependencies'=>['minecraft'=>'1.21.4','fabric-loader'=>'0.16']] + $packIndex, '1.21.4'), 'requires loader');
rejects(fn () => Pack::index($packIndex, '1.21.3'), 'pack requires exact MC');
$next = ['id'=>'packabcd','version'=>'version2','files'=>['abc12345'=>$plugin,'library1'=>$lib]];
$old = ['id'=>'packabcd','version'=>'version1','members'=>['abc12345','library1']];
check(Pack::merge($both, $old, $next) === $both, 'pack metadata-only update');
rejects(fn () => Pack::merge($both, null, $next), 'pack ownership collision');
rejects(fn () => Pack::merge($both, ['version'=>'version2'] + $old, $next), 'pack already current');

require_once __DIR__.'/../src/LoaderProfiles.php';
require_once __DIR__.'/../src/LoaderPack.php';
use MinecraftManager\LoaderPack;

foreach (['fabric'=>'0.16.14', 'forge'=>'52.1.0'] as $kind=>$version) {
    $index = [
        'formatVersion'=>1, 'game'=>'minecraft',
        'dependencies'=>['minecraft'=>'1.21.1', ($kind === 'fabric' ? 'fabric-loader' : 'forge')=>$version],
        'files'=>[[
            'path'=>'mods/demo.jar','downloads'=>[$plugin['url']],
            'fileSize'=>$plugin['size'],'hashes'=>['sha512'=>$plugin['hash']],
        ], ['path'=>'mods/client.jar', 'env'=>['server'=>'unsupported']]],
    ];
    check(array_keys(LoaderPack::manifest($index, $kind, $version)) === ['mods/demo.jar'], "$kind server files");
    rejects(fn () => LoaderPack::manifest($index, $kind, '0.0.0'), "$kind wrong loader version");
    $index['files'][0]['path'] = 'mods/../server.jar';
    rejects(fn () => LoaderPack::manifest($index, $kind, $version), "$kind path traversal refused");
}

foreach (['LuckPerms-Bukkit-5.4.137.jar'=>'LuckPerms', 'worldedit-bukkit-7.3.0.jar'=>'WorldEdit', 'ViaVersion-5.jar'=>'ViaVersion',
    'EssentialsX.jar'=>'EssentialsX', 'lithium-fabric-mc1.21.1-0.15.3.jar'=>'Lithium', 'Chunky-1.4.40.jar'=>'Chunky'] as $jar=>$title) {
    check(Paper::duplicate(['other.jar', $jar], [$title]) === $jar, "own copy of $title found");
}
check(Paper::duplicate(['ViaVersionStatus-1.0.jar', 'EssentialsXChat-2.20.jar'], ['ViaVersion', 'EssentialsX']) === null, 'similar names are no duplicates');

$modded = ['loaders'=>['forge']] + $v;
check(Plan::artifact($modded, '1.21.4', 'forge')['id'] === 'abc12345', 'forge release');
rejects(fn () => Plan::artifact($modded, '1.21.4'), 'forge mod refused on paper');
rejects(fn () => Plan::artifact($v, '1.21.4', 'forge'), 'paper plugin refused on forge');
check(LoaderPack::projects(['mods/a.jar'=>['url'=>$plugin['url']], 'config/a.toml'=>['data'=>'x']]) === ['abc12345'], 'pack projects');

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

$languages = array_map(fn ($code) => require __DIR__."/../lang/$code/strings.php", ['de', 'en']);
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
