<?php

return [
    'enabled' => (bool) env('AQER_UGC_POLICY_ENABLED', false),
    'version' => env('AQER_UGC_POLICY_VERSION'),
    'effective_at' => env('AQER_UGC_POLICY_EFFECTIVE_AT'),
    'locale' => env('AQER_UGC_POLICY_LOCALE'),
    'terms_url' => env('AQER_UGC_TERMS_URL'),
    'rules_url' => env('AQER_UGC_RULES_URL'),
    'approval_reference' => env('AQER_UGC_POLICY_APPROVAL_REFERENCE'),
];
