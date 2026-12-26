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
