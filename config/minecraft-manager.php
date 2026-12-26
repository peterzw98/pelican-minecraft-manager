<?php

return [
    'loader_eggs' => ['fabric'=>env('MM_FABRIC_EGG'), 'forge'=>env('MM_FORGE_EGG')],
    'paper_eggs' => array_filter(array_map('trim', explode(',', (string) env('MM_PAPER_EGGS', '')))),
];
