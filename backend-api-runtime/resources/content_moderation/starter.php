<?php

// Reviewed starter vocabulary, not a claim of exhaustive dialect coverage.
// All surfaces and the environment hard switch are OFF until an approved rollout.
// Ambiguous dialect/context categories go to human review; no account sanctions.
$groups = [
    'insults' => [
        'ar' => ['قليل أدب', 'عديم الأدب', 'يا غبي', 'يا أحمق', 'يا حقير', 'يا قذر', 'يا كلب', 'ابن الكلب', 'يا حمار', 'يا نذل', 'يا وسخ', 'يا تافه'],
        'ar-YE' => ['يا قليل الحيا', 'عديم الحيا', 'قليل حيا', 'يا عيب الشوم', 'يا عديم الناموس'],
        'en' => ['fuck you', 'fucking idiot', 'asshole', 'bastard', 'bullshit', 'son of a bitch', 'you idiot'],
    ],
    'sexual' => [
        'ar' => ['فيديو إباحي', 'صور إباحية', 'محتوى إباحي', 'ممارسة الجنس', 'نكاح مدفوع'],
        'ar-YE' => ['مقطع إباحي', 'مقاطع إباحية'],
        'en' => ['hardcore porn', 'porn videos', 'pornographic images', 'explicit sex', 'sex for money'],
    ],
    'harassment' => [
        'ar' => ['أرسل صورك عارية', 'سأفضح صورك', 'سوف أفضحك', 'لن أتركك بحالك'],
        'ar-YE' => ['بافضح صورك', 'بافضحك', 'ما باخليك بحالك'],
        'en' => ['send me nudes', 'i will leak your photos', 'i will expose your photos'],
    ],
    'threats' => [
        'ar' => ['سأقتلك', 'سوف أقتلك', 'سأحرق بيتك', 'سوف أحرق بيتك', 'سأذبحك'],
        'ar-YE' => ['باقتلك', 'باحرق بيتك', 'باذبحك'],
        'en' => ['i will kill you', 'i will burn your house', 'i will stab you'],
    ],
    'hate' => [
        'ar' => ['عرق أدنى', 'جنس أدنى', 'اطردوا هذه الطائفة', 'اقتلوا هذه الطائفة'],
        'ar-YE' => ['يا عنصري'],
        'en' => ['inferior race', 'racial extermination', 'kill all immigrants'],
    ],
    'spam' => [
        'ar' => ['أرسل كلمة مرورك', 'أرسل رمز التحقق لتربح', 'ربح مضمون بدون مخاطرة', 'انشر هذا الرابط في عشر مجموعات'],
        'ar-YE' => ['ارسل كلمة السر حقك', 'ارسل رمز التحقق حقك'],
        'en' => ['send me your password', 'send your verification code to win', 'guaranteed profit with no risk'],
    ],
];
$rules = [];
foreach ($groups as $category => $languages) foreach ($languages as $language => $patterns) {
    foreach ($patterns as $i => $pattern) $rules[] = [
        'key' => 'starter_'.$category.'_'.str_replace('-', '_', $language).'_'.$i,
        'kind' => 'literal', 'category' => $category, 'pattern' => $pattern,
        'language' => $language, 'surfaces' => [], 'enabled' => true, 'evasion' => true,
    ];
}
// Context-sensitive PII: do not match legitimate listing phone/contact/price fields.
foreach ([
    ['pii_ar_identity', 'ar', '(رقم الهوية|رقم البطاقة الشخصية)\s*[:：=]\s*[0-9]{6,20}'],
    ['pii_ar_bank', 'ar', '(رقم الحساب البنكي|رقم الحساب المصرفي)\s*[:：=]\s*[0-9]{8,30}'],
    ['pii_en_identity', 'en', '\\b(passport number|national id)\s*[:=]\s*[a-z0-9]{6,20}\\b'],
    ['pii_en_bank', 'en', '\\b(bank account number|credit card number)\s*[:=]\s*[0-9]{8,19}\\b'],
] as [$key, $language, $pattern]) $rules[] = [
    'key' => $key, 'kind' => 'regex', 'category' => 'personal_data', 'pattern' => $pattern,
    'language' => $language, 'surfaces' => ['listing', 'comment', 'rating', 'public_name', 'public_text'],
    'enabled' => true, 'evasion' => false,
];
// Exceptions protect only their own span and category. They never allow an entire post.
foreach ([
    ['insults', 'ar', 'حمار وحشي'], ['insults', 'ar', 'رأس الحمار'],
    ['insults', 'ar-YE', 'عيب الشوم من السباك'],
    ['insults', 'en', 'Scunthorpe'], ['insults', 'en', 'Essex'],
    ['insults', 'en', 'assess the property'], ['insults', 'en', 'glass apartment'],
    ['sexual', 'ar', 'حماية الأطفال من الصور الإباحية'],
    ['sexual', 'en', 'report pornographic images'],
] as $i => [$category, $language, $pattern]) $rules[] = [
    'key' => 'starter_exception_'.$i, 'kind' => 'exception', 'category' => $category,
    'pattern' => $pattern, 'language' => $language, 'surfaces' => [], 'enabled' => true, 'evasion' => true,
];
return $rules;
