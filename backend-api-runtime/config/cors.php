<?php

$webOrigins = env('AQER_WEB_ORIGINS');
$patterns = [];
$sessionOrigins = \App\Services\WebSessionService::parseOrigins((string) env('AQER_WEB_SESSION_ORIGINS', ''));
$webCredentials = (bool) env('AQER_WEB_SESSION_ENABLED', false) && $sessionOrigins !== [];

foreach (explode(',', (string) $webOrigins) as $entry) {
    $origin = trim($entry);

    if (preg_match('#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z#', $origin) === 1) {
        $patterns[] = '#\A'.preg_quote($origin, '#').'\z#';
    }
}

return [
    'paths' => ['api/*', 'sanctum/csrf-cookie'],
    'allowed_methods' => ['*'],
    // Cookie mode is opt-in and uses only its explicit HTTPS origins. It must
    // never inherit the legacy wildcard intended for bearer-only deployments.
    // Use anchored patterns so the CORS library checks even a one-origin
    // deployment instead of emitting that origin unconditionally.
    'allowed_origins' => $webCredentials ? [] : ($webOrigins === null ? ['*'] : []),
    'allowed_origins_patterns' => $webCredentials
        ? array_map(fn (string $origin) => '#\A'.preg_quote($origin, '#').'\z#', $sessionOrigins)
        : $patterns,
    'allowed_headers' => ['*'],
    // Browsers otherwise hide retry instructions and the correlation identifier
    // even when the response itself is allowed by the origin policy.
    'exposed_headers' => ['Retry-After', 'X-Request-ID'],
    'max_age' => 0,
    'supports_credentials' => $webCredentials,
];
