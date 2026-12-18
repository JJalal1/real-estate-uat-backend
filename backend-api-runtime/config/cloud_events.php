<?php

return [
    'dispatch' => env('AQER_CLOUD_EVENTS_DISPATCH', false),
    'worker_only' => env('AQER_CLOUD_EVENTS_WORKER_ONLY', false),
    'receive' => env('AQER_CLOUD_EVENTS_RECEIVE', false),
    'image_uploads' => env('AQER_GCS_DRAFT_UPLOADS', false),
    'availability_per_listing' => env('AQER_CLOUD_AVAILABILITY_PER_LISTING', false),
    'push' => env('AQER_CLOUD_PUSH', false),
    'availability' => env('AQER_CLOUD_AVAILABILITY', false),
    'moderation' => env('AQER_CLOUD_MODERATION_DEADLINES', false),
    'upload_origins' => env('AQER_GCS_UPLOAD_ORIGINS', ''),
    'project' => env('AQER_CLOUD_TASKS_PROJECT'),
    'region' => env('AQER_CLOUD_TASKS_REGION', 'me-central1'),
    'queue' => env('AQER_CLOUD_TASKS_QUEUE', 'aqer-doha-events'),
    'worker_origin' => env('AQER_CLOUD_TASKS_WORKER_ORIGIN'),
    'invoker' => env('AQER_CLOUD_TASKS_INVOKER'),
    'signing_key' => env('AQER_CLOUD_TASKS_SIGNING_KEY'),
    'max_attempts' => max(1, (int) env('AQER_CLOUD_TASKS_MAX_ATTEMPTS', 5)),
];
