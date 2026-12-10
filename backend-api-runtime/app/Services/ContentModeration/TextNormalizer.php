<?php

namespace App\Services\ContentModeration;

/** Canonical matching text only. Never overwrites the user's original content. */
final class TextNormalizer
{
    /** Canonical bytes retain their original grapheme boundaries for safe masking. */
    public function mapped(string $text, bool $evasion = false): MappedText
    {
        if (!mb_check_encoding($text, 'UTF-8')) throw new \InvalidArgumentException('Invalid UTF-8 text.');
        preg_match_all('/\X/u', $text, $graphemes, PREG_OFFSET_CAPTURE);
        $tokens = []; $canonical = [];
        foreach ($graphemes[0] as [$original, $offset]) {
            // A bounded per-input grapheme cache avoids repeating Unicode
            // normalization for every occurrence of the same Arabic/Latin letter.
            $normalized = $canonical[$original] ??= (preg_match('/^\s+$/u', $original) ? ' ' : $this->normalize($original));
            if ($normalized === '') continue;
            foreach (mb_str_split($normalized, 1, 'UTF-8') as $character) {
                $tokens[] = [$character, $offset, $offset + strlen($original)];
            }
        }
        if ($evasion) {
            // Join punctuation-separated letters and groups of individually spaced
            // letters, but retain normal word spaces and Unicode word boundaries.
            $joined = [];
            foreach ($tokens as $i => $token) {
                if (preg_match('/^[\p{P}\p{S}]$/u', $token[0])
                    && isset($tokens[$i - 1], $tokens[$i + 1])
                    && preg_match('/^[\p{L}\p{N}\p{P}\p{S}]$/u', $tokens[$i - 1][0])
                    && preg_match('/^[\p{L}\p{N}\p{P}\p{S}]$/u', $tokens[$i + 1][0])) continue;
                $joined[] = $token;
            }
            $tokens = $joined;
            // Only single-letter token runs (three or more) lose their spaces.
            for ($i = 0; $i < count($tokens); $i++) {
                if (!preg_match('/^\p{L}$/u', $tokens[$i][0]) || ($i > 0 && $tokens[$i - 1][0] !== ' ')) continue;
                $end = $i;
                while (isset($tokens[$end + 2]) && $tokens[$end + 1][0] === ' '
                    && preg_match('/^\p{L}$/u', $tokens[$end + 2][0])
                    && (!isset($tokens[$end + 3]) || $tokens[$end + 3][0] === ' ')) $end += 2;
                if ($end - $i >= 4) for ($j = $i + 1; $j < $end; $j += 2) $tokens[$j][0] = '';
                $i = max($i, $end);
            }
        }
        $result = ''; $segments = []; $previous = null;
        foreach ($tokens as [$character, $start, $end]) {
            if ($character === '') continue;
            if (($character === ' ' && ($previous === ' ' || $result === ''))
                || ($evasion && $character === $previous && preg_match('/^[\p{L}\p{N}]$/u', $character))) {
                if ($segments !== []) $segments[array_key_last($segments)][3] = $end;
                continue;
            }
            $position = strlen($result); $result .= $character;
            $segments[] = [$position, strlen($result), $start, $end];
            $previous = $character;
        }
        if (str_ends_with($result, ' ')) { $result = substr($result, 0, -1); array_pop($segments); }
        return new MappedText($result, $segments);
    }

    public function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new \InvalidArgumentException('Invalid UTF-8 text.');
        }
        // Symfony's existing intl normalizer polyfill also provides this class.
        if (class_exists(\Normalizer::class)) {
            $text = \Normalizer::normalize($text, \Normalizer::FORM_KC) ?: $text;
        }
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06ED}\x{0640}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $text) ?? $text;
        $text = strtr($text, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي',
            'ئ' => 'ي', 'ؤ' => 'و', 'ی' => 'ي', 'ک' => 'ك',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        // Preserve word boundaries and taa marbuta. Do not merge unrelated words
        // or globally rewrite Yemeni dialect/name/place spellings.
        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
