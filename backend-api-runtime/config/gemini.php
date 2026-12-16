<?php

return [
    // The existing Render secret is read only by Laravel. No client key.
    'enabled' => filter_var(env('GEMINI_ENABLED', in_array(env('APP_ENV'), ['uat', 'staging'], true)), FILTER_VALIDATE_BOOLEAN),
    'key' => env('GEMINI_API_KEY'),
    'model' => env('GEMINI_MODEL', 'gemini-3.1-flash-lite'),
    'support_model' => env('GEMINI_SUPPORT_MODEL'),
    'support_thinking_level' => env('GEMINI_SUPPORT_THINKING_LEVEL'),
    'daily_limit' => max(1, min(5000, (int) env('GEMINI_DAILY_LIMIT', 200))),
    'user_daily_limit' => max(1, min(5000, (int) env('GEMINI_USER_DAILY_LIMIT', 30))),
    'task_daily_limits' => json_decode((string) env('GEMINI_TASK_DAILY_LIMITS', '{}'), true),
    'repeat_cooldown_seconds' => max(0, min(30, (int) env('GEMINI_REPEAT_COOLDOWN_SECONDS', 0))),
    'timeout' => max(5, min(40, (int) env('GEMINI_TIMEOUT_SECONDS', 25))),
    'efficient_prompts' => filter_var(env('GEMINI_EFFICIENT_PROMPTS', false), FILTER_VALIDATE_BOOLEAN),
    'provider_stream' => filter_var(env('GEMINI_PROVIDER_STREAM', false), FILTER_VALIDATE_BOOLEAN),
    'measure_usage' => filter_var(env('GEMINI_MEASURE_USAGE', false), FILTER_VALIDATE_BOOLEAN),
    'private_support_text' => filter_var(env('GEMINI_PRIVATE_SUPPORT_TEXT_APPROVED', false), FILTER_VALIDATE_BOOLEAN),
    'private_support_images' => filter_var(env('GEMINI_PRIVATE_SUPPORT_IMAGES_APPROVED', false), FILTER_VALIDATE_BOOLEAN),
];
