<?php

return [
    'reminders_via_scheduler' => env('AQER_REMINDERS_VIA_SCHEDULER', false),
    'discovery_search_cache' => env('AQER_DISCOVERY_SEARCH_CACHE'),
    'discovery_cache_public_feeds' => env('AQER_DISCOVERY_CACHE_PUBLIC_FEEDS', false),
    'discovery_cache_seconds' => env('AQER_DISCOVERY_CACHE_SECONDS', 15),
    // Numeric synthetic diagnostics only. Never enabled for production requests.
    'synthetic_timing' => env('AQER_SYNTHETIC_TIMING', false),

    // Every producer is opt-in. Each queue has its own consumer process.
    'features' => [
        'push_messages' => env('BG_PUSH_MESSAGES', false),
        'push_other' => env('BG_PUSH_OTHER', false),
        'broker_reminders' => env('BG_BROKER_REMINDERS', false),
        'availability' => env('BG_AVAILABILITY', false),
        'instant_search' => env('BG_INSTANT_SEARCH', false),
        'daily_search' => env('BG_DAILY_SEARCH', false),
        'favorite_price' => env('BG_FAVORITE_PRICE', false),
        'images' => env('BG_IMAGES', false),
        'duplicates' => env('BG_DUPLICATES', false),
        'receivables' => env('BG_RECEIVABLES', false),
        'entitlements' => env('BG_ENTITLEMENTS', false),
        'listing_expiry' => env('BG_LISTING_EXPIRY', false),
        'reports' => env('BG_REPORTS', false),
    ],
    'registration' => env('BG_PUSH_REGISTRATION', env('PUSH_NOTIFICATIONS_ENABLED', false)),
    'capacity' => (int) env('BG_QUEUE_CAPACITY', 200),
    'receivable_lead_minutes' => (int) env('BG_RECEIVABLE_LEAD_MINUTES', 0),
    'entitlement_lead_minutes' => (int) env('BG_ENTITLEMENT_LEAD_MINUTES', 0),
    'expiry_lead_minutes' => (int) env('BG_LISTING_EXPIRY_LEAD_MINUTES', 0),
    'sale_days' => (int) env('BG_SALE_EXPIRY_DAYS', 0),
    'rent_days' => (int) env('BG_RENT_EXPIRY_DAYS', 0),
];
