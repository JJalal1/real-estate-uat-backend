<?php

use App\Services\WebSessionService;

return [
    'public_entry' => (bool) env('AQARI_WEB_PUBLIC_ENTRY', false),
    // Review candidate only. Enable after Work/Codex agree the first-party
    // topology and browser acceptance; this does not support third-party cookies.
    'enabled' => env('AQER_WEB_SESSION_ENABLED', false),
    'origins' => WebSessionService::parseOrigins((string) env('AQER_WEB_SESSION_ORIGINS', '')),
    'site_domain' => env('AQER_WEB_SESSION_SITE_DOMAIN'),
];
