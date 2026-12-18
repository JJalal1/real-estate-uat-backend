<?php

namespace App\Services\ContentModeration;

final class CatalogDefaults
{
    public const CATEGORIES = [
        'insults' => 'السب والقذف', 'sexual' => 'المحتوى الجنسي الصريح',
        'harassment' => 'التحرش والمضايقة', 'threats' => 'التهديد والتحريض',
        'hate' => 'العنصرية والكراهية', 'spam' => 'الإزعاج والاحتيال',
        'personal_data' => 'البيانات الشخصية المحظورة علنًا',
    ];
    public const LABELS = [
        'listing' => 'الإعلانات العقارية', 'comment' => 'التعليقات', 'rating' => 'التقييمات',
        'public_name' => 'الأسماء العامة', 'public_text' => 'النصوص العامة',
        'private_message' => 'الرسائل الخاصة',
    ];
    public const ACTIONS = ['allow', 'hide', 'block', 'review'];
    public const LANGUAGES = ['ar', 'ar-YE', 'en'];

    public static function surfaces(): array
    {
        return array_fill_keys(array_keys(self::LABELS), false);
    }

    public static function policies(): array
    {
        $defaults = ['insults' => 'hide', 'sexual' => 'block', 'harassment' => 'review',
            'threats' => 'block', 'hate' => 'review', 'spam' => 'review', 'personal_data' => 'review'];
        $policies = [];
        foreach (self::LABELS as $surface => $_) {
            foreach ($defaults as $category => $action) {
                // Contact details legitimately exchanged privately are not public PII.
                $policies[$surface][$category] = $surface === 'private_message' && $category === 'personal_data' ? 'allow' : $action;
            }
        }
        return $policies;
    }
}
