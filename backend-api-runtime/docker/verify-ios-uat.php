<?php

declare(strict_types=1);

$projectRef = (string) getenv('AQER_IOS_UAT_SUPABASE_PROJECT_REF');
$storageUrl = rtrim((string) getenv('SUPABASE_URL'), '/');

if (getenv('APP_ENV') !== 'staging'
    || getenv('DB_CONNECTION') !== 'pgsql'
    || preg_match('/\A[a-z0-9]{20}\z/', $projectRef) !== 1
    || $storageUrl !== "https://{$projectRef}.supabase.co"
    || getenv('SUPABASE_STORAGE_BUCKET') !== 'aqer-ios-uat'
) {
    fwrite(STDERR, "iOS UAT requires its configured Supabase project and private bucket.\n");
    exit(1);
}

$connection = parse_url((string) getenv('DB_URL'));
if ($connection === false
    || ($connection['scheme'] ?? '') !== 'postgresql'
    || preg_match('/\Aaws-[0-9]+-[a-z0-9-]+\.pooler\.supabase\.com\z/', $connection['host'] ?? '') !== 1
    || ($connection['user'] ?? '') !== "postgres.{$projectRef}"
    || ($connection['port'] ?? null) !== 5432
    || ($connection['path'] ?? '') !== '/postgres'
    || array_key_exists('query', $connection)
    || array_key_exists('fragment', $connection)
    || in_array($connection['pass'] ?? '', ['', 'PUT_PASSWORD_HERE', '[YOUR-DATABASE-PASSWORD]'], true)
) {
    fwrite(STDERR, "DB_URL must use the iOS UAT project's Supabase session pooler.\n");
    exit(1);
}

$appKey = (string) getenv('APP_KEY');
$keyBytes = str_starts_with($appKey, 'base64:')
    ? base64_decode(substr($appKey, 7), true)
    : false;

if ($keyBytes === false || strlen($keyBytes) !== 32) {
    fwrite(STDERR, "APP_KEY must be a base64-encoded 32-byte Laravel key.\n");
    exit(1);
}

fwrite(STDOUT, "iOS UAT project and key configuration verified.\n");
