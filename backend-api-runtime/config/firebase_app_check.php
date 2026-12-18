<?php

return [
    // Observe on existing authenticated endpoints. Only the new verification
    // endpoint can require proof, independently of Laravel authentication.
    'mode' => env('AQER_FIREBASE_APP_CHECK_MODE', 'off'),
    'project_number' => env('AQER_FIREBASE_PROJECT_NUMBER'),
    'app_ids' => env('AQER_FIREBASE_APP_CHECK_APP_IDS', ''),
];
