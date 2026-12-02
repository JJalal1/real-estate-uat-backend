<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

final class IosUatDatabaseUrl
{
    public const POOLER_HOST_PATTERN = 'aws-[0-9]+-[a-z0-9-]+\.pooler\.supabase\.com';

    public static function normalize(string $url, string $projectRef): string
    {
        $url = trim($url);
        if ($url === '') {
            throw new InvalidArgumentException('DB_URL is missing from the iOS UAT service.');
        }

        // Match the fixed session-pooler address before encoding the password.
        // A raw delimiter inside the password cannot change the connection target.
        $pattern = '~\Apostgresql://(postgres\.[a-z0-9]{20}):([^\x00-\x1f\x7f]*)@('.self::POOLER_HOST_PATTERN.'):5432/postgres(?:\?sslmode=require)?\z~';
        if (preg_match($pattern, $url, $parts) !== 1) {
            throw new InvalidArgumentException('DB_URL must be a complete Supabase session pooler URI for PostgreSQL.');
        }

        [, $username, $passwordSegment, $host] = $parts;
        if ($username !== "postgres.{$projectRef}") {
            throw new InvalidArgumentException('DB_URL points to a different database project.');
        }

        $password = rawurldecode($passwordSegment);
        if (in_array($password, ['', 'PUT_PASSWORD_HERE', '[YOUR-DATABASE-PASSWORD]'], true)) {
            throw new InvalidArgumentException('DB_URL still needs the iOS UAT database password.');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $password) === 1) {
            throw new InvalidArgumentException('DB_URL contains an invalid database password format.');
        }

        return 'postgresql://'.$username.':'.rawurlencode($password).'@'.$host.':5432/postgres?sslmode=require';
    }
}
