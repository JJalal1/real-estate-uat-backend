<?php
declare(strict_types=1);

/** This entry exposes Laravel's API, never the protected website or task receiver. */
function aqariPublicAndroidPathAllowed(string $requestUri): bool
{
    // parse_url normalizes control characters, so reject them before parsing.
    if (preg_match('/[\\\\\x00-\x20\x7f]/', $requestUri)) {
        return false;
    }
    $path = parse_url($requestUri, PHP_URL_PATH);
    if (!is_string($path) || rawurldecode($path) !== $path
        || preg_match('/[\\\\\x00-\x20\x7f]/', $path)
        || str_contains($path, '//')
        || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path)
        || !str_starts_with($path, '/api/')) {
        return false;
    }

    return !preg_match('#^/api/(?:internal(?:/|$)|auth/(?:beta-password|web-session)(?:/|$))#i', $path);
}
