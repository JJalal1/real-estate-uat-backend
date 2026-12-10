<?php

return [
    // Candidate engine only. Production hooks/policies await the missing owner specification.
    // No middleware scans all requests and no model-save hook modifies stored text.
    'enabled' => (bool) env('AQER_CONTENT_MODERATION_ENABLED', false),
    // Intentionally empty: test vocabulary is not an approved production dictionary.
    'rules' => [],
];
