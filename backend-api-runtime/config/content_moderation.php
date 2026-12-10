<?php

return [
    // Hard deployment switch. An API administrator cannot override it.
    // Explicit content integrations only; passwords and technical payloads are not scanned.
    'enabled' => (bool) env('AQER_CONTENT_MODERATION_ENABLED', false),
    // Explicit pure-engine compatibility harness only; inspect() reads the catalog.
    'rules' => [],
    // Persisted catalog is authoritative for inspect(); rules above remain an
    // explicit side-effect-free harness for evaluate(), never a per-node override.
    'catalog_cache_seconds' => 300,
];
