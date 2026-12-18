<?php

$catalog = env('AQARI_LEGAL_CATALOG');
$catalogFile = env('AQARI_LEGAL_CATALOG_FILE');
if ($catalogFile !== null && $catalogFile !== '') {
    // A configured file is authoritative, including when it cannot be read.
    $contents = is_string($catalogFile) && is_file($catalogFile) ? @file_get_contents($catalogFile) : false;
    $catalog = $contents === false ? null : $contents;
}

return [
    'origin' => env('AQARI_LEGAL_ORIGIN'),
    'catalog' => $catalog,
    'use_for_ugc' => (bool) env('AQARI_LEGAL_USE_FOR_UGC', false),
    'registration_required' => (bool) env('AQARI_LEGAL_REGISTRATION_REQUIRED', false),
];
