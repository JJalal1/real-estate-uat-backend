<?php

return [
    'enabled' => (bool) env('AQARI_INFRASTRUCTURE_ENABLED', false),
    'sync_enabled' => (bool) env('AQARI_INFRASTRUCTURE_SYNC_ENABLED', false),
    'permission' => 'infrastructure.billing.read',
    'stale_hours' => 24,
    'invitation_minutes' => 20,
    'session_minutes' => 60,
    'iap_audience' => env('AQARI_ADMIN_IAP_AUDIENCE', ''),
    'iap_required' => (bool) env('AQARI_ADMIN_IAP_REQUIRED', false),
    'cloudflare' => [
        'token' => env('AQARI_CLOUDFLARE_BILLING_TOKEN', ''),
        'account_id' => env('AQARI_CLOUDFLARE_ACCOUNT_ID', ''),
        'zone' => 'aqariye.com',
    ],
    'google' => [
        'project' => 'aqer-yemen',
        'gemini_project' => env('AQARI_GEMINI_BILLING_PROJECT', ''),
        'billing_table' => env('AQARI_GOOGLE_BILLING_TABLE', ''),
        'billing_location' => 'me-central1',
        'maximum_bytes_billed' => 10485760,
    ],
    'render' => ['token' => env('AQARI_RENDER_READ_TOKEN', ''), 'service_ids' => array_values(array_filter(explode(',', (string) env('AQARI_RENDER_SERVICE_IDS', ''))))],
    'supabase' => ['token' => env('AQARI_SUPABASE_READ_TOKEN', ''), 'project_ids' => array_values(array_filter(explode(',', (string) env('AQARI_SUPABASE_PROJECT_IDS', ''))))],
];
