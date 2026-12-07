<?php

$webOrigins = env('AQER_WEB_ORIGINS');
$patterns = [];

foreach (explode(',', (string) $webOrigins) as $entry) {
    $origin = trim($entry);

    if (preg_match('#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z#', $origin) === 1) {
        $patterns[] = '#\A'.preg_quote($origin, '#').'\z#';
    }
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $webOrigins === null ? ['*'] : [],
    'allowed_origins_patterns' => $patterns,
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
