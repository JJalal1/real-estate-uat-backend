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

$appKey = (string) getenv('APP_KEY');
$keyBytes = str_starts_with($appKey, 'base64:')
    ? base64_decode(substr($appKey, 7), true)
    : false;

if ($keyBytes === false || strlen($keyBytes) !== 32) {
    fwrite(STDERR, "APP_KEY must be a base64-encoded 32-byte Laravel key.\n");
    exit(1);
}

if (getenv('AQER_IOS_UAT_DB_METHOD') === 'parameters') {
    if (preg_match('~\A'.IosUatDatabaseUrl::POOLER_HOST_PATTERN.'\z~', (string) getenv('DB_HOST')) !== 1
        || getenv('DB_PORT') !== '5432'
        || getenv('DB_DATABASE') !== 'postgres'
        || getenv('DB_USERNAME') !== "postgres.{$projectRef}"
        || getenv('DB_SSLMODE') !== 'require'
    ) {
        fwrite(STDERR, "Database connection parameters must match the iOS UAT project's session pooler.\n");
        exit(1);
    }

    if (in_array((string) getenv('DB_PASSWORD'), ['', 'PUT_PASSWORD_HERE', '[YOUR-DATABASE-PASSWORD]'], true)) {
        fwrite(STDERR, "DB_PASSWORD is missing from the iOS UAT service.\n");
        exit(1);
    }
} else {
    try {
        IosUatDatabaseUrl::normalize((string) getenv('DB_URL'), $projectRef);
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, $exception->getMessage()."\n");
        exit(1);
    }
}

fwrite(STDOUT, "iOS UAT project and key configuration verified.\n");
