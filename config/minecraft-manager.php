<?php

$variables = ['paper' => 'MM_PAPER_EGGS', 'purpur' => 'MM_PURPUR_EGG', 'spigot' => 'MM_SPIGOT_EGG', 'vanilla' => 'MM_VANILLA_EGG', 'fabric' => 'MM_FABRIC_EGG',
    'quilt' => 'MM_QUILT_EGG', 'forge' => 'MM_FORGE_EGG', 'neoforge' => 'MM_NEOFORGE_EGG', 'misc' => 'MM_MISC_EGGS'];
$eggs = [];
foreach ($variables as $kind => $variable) {
    $eggs[$kind] = array_values(array_filter(array_map('trim', explode(',', (string) env($variable, '')))));
}

return [
    'eggs' => $eggs,
    // Where the settings in the plugin list store the eggs
    'egg_variables' => $variables,
    // Pictures of items, loaded from Mojang and from the mods on the server
    'images' => (bool) env('MM_ITEM_IMAGES', false),
    'curseforge' => [
        'key' => env('MM_CURSEFORGE_KEY', ''),
        // Public mirror by a third party, only used without a key.
        'mirror' => (bool) env('MM_CURSEFORGE_MIRROR', false),
    ],
];
