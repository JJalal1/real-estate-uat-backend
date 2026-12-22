<?php
declare(strict_types=1);

require __DIR__.'/path-policy.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Aqari-Entry: android-public');

if (!aqariPublicAndroidPathAllowed((string) ($_SERVER['REQUEST_URI'] ?? '/'))) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"message":"Not found."}';
    return;
}

// The existing Laravel middleware owns authentication, RLS context, permissions,
// account eligibility, CSRF where applicable, and private media authorization.
require '/var/www/html/public/index.php';
