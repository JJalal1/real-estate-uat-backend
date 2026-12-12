<?php

return [
    'enabled' => (bool) env('ANDROID_RESTORE_ENABLED', false),
    'rp_id' => env('ANDROID_RESTORE_RP_ID', ''),
    'origins' => array_values(array_filter(array_map(
        'trim', explode(',', (string) env('ANDROID_RESTORE_ORIGINS', ''))
    ))),
];
