<?php

declare(strict_types=1);

use App\Support\IosUatDatabaseUrl;

require_once dirname(__DIR__).'/app/Support/IosUatDatabaseUrl.php';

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

try {
    IosUatDatabaseUrl::normalize((string) getenv('DB_URL'), $projectRef);
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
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
