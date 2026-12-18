<?php

namespace App\Services;

class AiInputPrivacy
{
    public static function containsSecrets(string $text): bool
    {
        return preg_match('/(?:OTP|password|رمز\s+(?:الدخول|التحقق|التأكيد)|كلمة\s+المرور|رقم\s+(?:الهوية|الحساب\s+البنكي)|IBAN)\s*(?:هو\s*)?[:：=]?\s*[^\s،؛]{3,}/iu', $text) === 1
            || preg_match('/(?<!\w)(?:AIza[0-9A-Za-z_-]{30,}|Bearer\s+[0-9A-Za-z._~-]{12,})/iu', $text) === 1;
    }

    public static function publicText(string $text, int $limit): string
    {
        if (self::containsSecrets($text)) return '';
        $text = preg_replace('/https?:\/\/[^\s]+|[\pL\pN._%+-]+@[\pL\pN.-]+\.[\pL]{2,}|(?<![\pL\pN])(?:\+?\p{Nd}[ .()-]*){7,}(?!\p{Nd})/iu', ' ', strip_tags($text));
        return mb_substr(trim(preg_replace('/[\s\p{C}]+/u', ' ', $text ?? '') ?? ''), 0, $limit);
    }
}
