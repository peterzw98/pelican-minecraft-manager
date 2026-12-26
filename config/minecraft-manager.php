<?php

return [
    'paper_eggs' => array_filter(array_map('trim', explode(',', (string) env('MM_PAPER_EGGS', '')))),
];
