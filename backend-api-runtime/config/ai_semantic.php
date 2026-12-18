<?php

return [
    'enabled' => filter_var(env('AQER_SEMANTIC_EXPERIMENT', false), FILTER_VALIDATE_BOOLEAN),
    'driver' => env('AQER_SEMANTIC_DRIVER', 'portable'),
    'min_similarity' => .55,
];
