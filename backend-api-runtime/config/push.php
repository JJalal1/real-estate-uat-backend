<?php

return [
    'enabled' => (bool) env('PUSH_NOTIFICATIONS_ENABLED', false),
    'provider' => env('PUSH_PROVIDER', 'fcm'),
    'queue_connection' => 'database',
    'queue' => 'push',
    'web' => [
        'enabled' => env('FCM_WEB_PUSH_ENABLED', false),
        'origin' => env('FCM_WEB_PUSH_ORIGIN'),
        'app_id' => env('FCM_WEB_APP_ID'),
        'api_key' => env('FCM_WEB_PUBLIC_API_KEY'),
        'vapid_public_key' => env('FCM_WEB_VAPID_PUBLIC_KEY'),
        'app_check_site_key' => env('FCM_WEB_APP_CHECK_SITE_KEY'),
        'manual_performance' => env('FCM_WEB_MANUAL_PERFORMANCE',false),
        'analytics_measurement_id' => env('FCM_WEB_ANALYTICS_MEASUREMENT_ID'),
    ],
    'fcm' => [
        'metadata_identity' => env('FCM_USE_METADATA_IDENTITY', false),
        'project_id' => env('FCM_PROJECT_ID'),
        'allow_aqer_yemen_in_production' => filter_var(env('FCM_ALLOW_AQER_YEMEN_IN_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
        'allow_android_beta_in_production' => filter_var(env('FCM_ALLOW_ANDROID_BETA_IN_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN),
        'android_package' => env('FCM_ANDROID_PACKAGE', in_array(env('APP_ENV'), ['staging', 'testing'], true) ? 'com.aqer.yemen.uat' : ''),
        'ios_bundle_id' => env('FCM_IOS_BUNDLE_ID'),
        'service_account_file' => env('FCM_SERVICE_ACCOUNT_FILE'),
        'service_account_json_base64' => env('FCM_SERVICE_ACCOUNT_JSON_BASE64'),
        'connect_timeout_seconds' => (int) env('FCM_CONNECT_TIMEOUT_SECONDS', 5),
        'timeout_seconds' => (int) env('FCM_TIMEOUT_SECONDS', 10),
    ],
];
