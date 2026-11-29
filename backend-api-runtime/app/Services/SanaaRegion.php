<?php

namespace App\Services;

final class SanaaRegion
{
    public const CODE = 'SANAA';
    public const LEGACY_CODE = 'AMANAT_AL_ASIMAH';

    public static function matchesGovernorateName(string $value): bool
    {
        $name = preg_replace('/^(?:محافظ[ةه]|مدين[ةه])\s+/u', '', trim(self::text($value)));

        return preg_match('/\A(?:صنعاء|صنعا|Sana[’\'ʿ]?a|AMANAT_AL_ASIMAH)\z/iu', $name ?? '') === 1;
    }

    public static function text(string $value): string
    {
        return preg_replace('/(?:[أإاآ]مان[ةه]\s+العاصم[ةه]|Amanat[ _-]+(?:Al[ _-]+)?Asimah|Sana[’\'ʿ]?a City)/iu', 'صنعاء', $value) ?? $value;
    }

    public static function code(string $value): string
    {
        return strtoupper(trim($value)) === self::LEGACY_CODE ? self::CODE : $value;
    }

    public static function fields(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::fields($value);
            } elseif (is_string($value)) {
                if (in_array($key, ['governorate_code', 'province_code', 'region_code'], true)) {
                    $data[$key] = self::code($value);
                } elseif (in_array($key, ['governorate','marketplace_governorate','province','city','address','formatted_address','governorate_name','label'], true)) {
                    $data[$key] = self::text($value);
                }
            }
        }
        return $data;
    }
}
