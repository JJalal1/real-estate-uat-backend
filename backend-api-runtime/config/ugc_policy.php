<?php

return [
    'enabled' => (bool) env('AQER_UGC_POLICY_ENABLED', false),
    'version' => env('AQER_UGC_POLICY_VERSION'),
    'effective_at' => env('AQER_UGC_POLICY_EFFECTIVE_AT'),
    'locale' => env('AQER_UGC_POLICY_LOCALE'),
    'terms_url' => env('AQER_UGC_TERMS_URL'),
    'rules_url' => env('AQER_UGC_RULES_URL'),
    'approval_reference' => env('AQER_UGC_POLICY_APPROVAL_REFERENCE'),
    'immediate_review_reasons' => array_values(array_filter(array_map('trim', explode(',', (string) env('AQER_UGC_IMMEDIATE_REVIEW_REASONS', ''))))),
    'require_private_evidence_purpose' => (bool) env('AQER_UGC_REQUIRE_PRIVATE_EVIDENCE_PURPOSE', false),
    'appeal_window_hours' => env('AQER_UGC_APPEAL_WINDOW_HOURS', 14 * 24),
];
