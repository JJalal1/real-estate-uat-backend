<?php

return [
    'uploads' => env('AQER_LISTING_VIDEO_UPLOADS', false),
    'playback' => env('AQER_LISTING_VIDEO_PLAYBACK', false),
    'process' => env('AQER_LISTING_VIDEO_PROCESS', false),
    'worker_only' => env('AQER_LISTING_VIDEO_WORKER_ONLY', false),
    'max_seconds' => max(1, min(120, (int) env('AQER_LISTING_VIDEO_SECONDS', 90))),
    'max_bytes' => max(1, min(50 * 1024 * 1024, (int) env('AQER_LISTING_VIDEO_BYTES', 50 * 1024 * 1024))),
    'queue' => env('AQER_CLOUD_TASKS_VIDEO_QUEUE', 'aqari-video'),
    'worker_origin' => env('AQER_CLOUD_TASKS_VIDEO_WORKER_ORIGIN'),
    'invoker' => env('AQER_CLOUD_TASKS_VIDEO_INVOKER'),
    'signing_key' => env('AQER_CLOUD_TASKS_VIDEO_SIGNING_KEY'),
];
