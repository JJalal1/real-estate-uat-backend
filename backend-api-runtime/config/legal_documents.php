<?php

return [
    'origin' => env('AQARI_LEGAL_ORIGIN'),
    'catalog' => env('AQARI_LEGAL_CATALOG'),
    'use_for_ugc' => (bool) env('AQARI_LEGAL_USE_FOR_UGC', false),
];
