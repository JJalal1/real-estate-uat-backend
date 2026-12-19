<?php

return [
    'public_indexing' => filter_var(env('AQARI_PUBLIC_INDEXING_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'beta_password_login' => filter_var(env('AQARI_BETA_PASSWORD_LOGIN_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'android' => [
        'minimum_supported_build' => (int) env('ANDROID_MIN_SUPPORTED_BUILD', 1),
        'latest_build' => (int) env('ANDROID_LATEST_BUILD', 1124),
        'store_url' => env('ANDROID_STORE_URL'),
        'message' => env('ANDROID_UPDATE_MESSAGE', 'يتوفر إصدار أحدث من عقار.'),
    ],
    'ios' => [
        'minimum_supported_build' => (int) env('IOS_MIN_SUPPORTED_BUILD', 1),
        'latest_build' => (int) env('IOS_LATEST_BUILD', 1),
        'store_url' => env('IOS_STORE_URL'),
        'message' => env('IOS_UPDATE_MESSAGE', 'يتوفر إصدار أحدث من عقار.'),
    ],
];
