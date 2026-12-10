<?php

namespace App\Services\ContentModeration;

/** Canonical matching text only. Never overwrites the user's original content. */
final class TextNormalizer
{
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
