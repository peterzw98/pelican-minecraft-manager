<?php

return [
    'loader_server' => (string) env('MM_LOADER_SERVER', ''),
    'loader_eggs' => ['fabric'=>env('MM_FABRIC_EGG'), 'forge'=>env('MM_FORGE_EGG')],
    'lab_server' => (string) env('MM_LAB_SERVER', ''),
    'paper_eggs' => array_filter(array_map('trim', explode(',', (string) env('MM_PAPER_EGGS', '')))),
];
