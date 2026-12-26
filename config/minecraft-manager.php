<?php

return [
    'lab_server' => (string) env('MM_LAB_SERVER', ''),
    'paper_eggs' => array_filter(array_map('trim', explode(',', (string) env('MM_PAPER_EGGS', '')))),
];
