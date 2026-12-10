<?php

namespace App\Services\ContentModeration;

final class BoundedRegex
{
    public const MAX_BYTES = 256;

    /** Accept a pattern body, never caller-controlled delimiters/modifiers/PCRE verbs. */
    public function compile(string $body): string
    {
        if ($body === '' || strlen($body) > self::MAX_BYTES || !mb_check_encoding($body, 'UTF-8')
            || str_contains($body, '~') || str_contains($body, '\\C')
            || str_contains($body, '(*') || str_contains($body, '(?')
            || str_contains($body, '\\g<') || str_contains($body, "\\g'")) {
            throw new \InvalidArgumentException('Unsupported regular expression.');
        }
        $pattern = '~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)' . $body . '~iu';
        if (@preg_match($pattern, '') === false || @preg_match($pattern, '') === 1) {
            throw new \InvalidArgumentException('Invalid or empty-matching regular expression.');
        }
        return $pattern;
    }

    public function search(string $pattern, string $text, int $budget = 256): array
    {
        $matches = []; $offset = 0;
        while ($offset < strlen($text)) {
            $result = @preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);
            if ($result === false) return ['matches' => $matches, 'exhausted' => true];
            if ($result === 0) break;
            $start = $match[0][1]; $end = $start + strlen($match[0][0]);
            if ($end <= $start || count($matches) >= $budget) return ['matches' => $matches, 'exhausted' => true];
            $matches[] = ['start' => $start, 'end' => $end];
            $offset = $end;
        }
        return ['matches' => $matches, 'exhausted' => false];
    }
}
