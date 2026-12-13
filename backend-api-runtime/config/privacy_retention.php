<?php

return [
    'approval_reference' => env('AQARI_RETENTION_APPROVAL_REFERENCE'),
    'rules' => env('AQARI_RETENTION_RULES', ''),
    'cleanup_enabled' => (bool) env('AQARI_ERASURE_CLEANUP_ENABLED', false),
    'retired_image_watermark_hashes' => env('AQARI_RETIRED_IMAGE_WATERMARK_HASHES', ''),
];
