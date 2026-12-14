<?php
// Deployment overlay: approved website files and application logic stay intact.
declare(strict_types=1);

function aqariVersionedAssets(string $html, string $tree): string
{
    if (!preg_match('/^[a-f0-9]{40}$/D', $tree)) throw new InvalidArgumentException('Pinned website tree required.');
    return preg_replace_callback('/((?:src|href)=["\x27])([^"\x27]+\.(?:js|css)(?:\?[^"\x27]*)?)(["\x27])/i',
        static function (array $match) use ($tree): string {
            $url = $match[2];
            if (str_starts_with($url, '//') || parse_url($url, PHP_URL_SCHEME) !== null || parse_url($url, PHP_URL_HOST) !== null) return $match[0];
            $separator = str_contains($url, '?') ? '&amp;' : '?';
            return $match[1].$url.$separator.'aqari_build='.$tree.$match[3];
        }, $html);
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if (count($argv) !== 3 || !is_file($argv[1])) exit(1);
    $original = file_get_contents($argv[1]);
    $versioned = aqariVersionedAssets($original, $argv[2]);
    if ($versioned === $original || file_put_contents($argv[1], $versioned) === false) exit(1);
}
