<?php

// Public fields only. Private messages keep their existing catalog and handling.
$publicSurfaces = ['listing', 'comment', 'rating', 'public_name', 'public_text'];
$phrases = [
    'insults' => [
        'ar' => ['يا سافل', 'يا عديم التربية', 'أنت عديم الاحترام', 'أنت شخص تافه'],
        'ar-YE' => ['يا قليل المروّة', 'يا عديم الحشمة', 'يا عديم المروّة'],
        'en' => ['you worthless idiot', 'you disgusting pig', 'you pathetic moron'],
    ],
    'harassment' => [
        'ar' => ['سأنشر صورك إن لم تدفع', 'ادفع وإلا نشرت صورك', 'سأنشر صورك الخاصة', 'سأرسل صورك لأهلك'],
        'ar-YE' => ['باخذ صورك وأنشرها', 'ادفع وإلا بافضحك'],
        'en' => ['pay or i will leak your photos', 'pay up or i will expose you', 'i will share your private photos'],
    ],
    'threats' => [
        'ar' => ['سوف أعتدي عليك', 'سأعتدي عليك', 'سأضربك في بيتك', 'سأؤذي عائلتك'],
        'ar-YE' => ['باضربك قدام بيتك', 'باضر عيالك'],
        'en' => ['i will hurt your family', 'i will attack you', 'i will assault you'],
    ],
    'hate' => [
        'ar' => ['اطردوا السكان بسبب دينهم', 'احرموا هؤلاء من السكن بسبب أصلهم'],
        'ar-YE' => ['اطردوهم من الحارة بسبب دينهم'],
        'en' => ['drive them out because of their religion', 'deny housing to them because of their ethnicity'],
    ],
    'spam' => [
        'ar' => ['أعطني رمز تسجيل الدخول', 'أرسل لي رمز الدخول لاستلام الجائزة', 'أرسل رمز التحقق لتحرير العقد'],
        'ar-YE' => ['هات رمز التحقق حقك', 'ارسل لي رقم التحقق حقك', 'أرسل رمز الدخول عشان تستلم الجائزة'],
        'en' => ['give me your login code', 'send your login code to claim your prize', 'send me the code to unlock your account'],
    ],
    'sexual' => [
        'ar' => ['مقاطع جنسية صريحة', 'بيع صور جنسية'],
        'en' => ['explicit sexual videos', 'buy pornographic videos'],
    ],
];

$rules = [];
foreach ($phrases as $category => $languages) {
    foreach ($languages as $language => $patterns) {
        foreach ($patterns as $index => $pattern) {
            $key = 'package_i_'.$category.'_'.str_replace('-', '_', $language).'_'.$index;
            $rules[] = [
                'key' => $key, 'kind' => 'literal', 'category' => $category, 'pattern' => $pattern,
                'language' => $language, 'surfaces' => $publicSurfaces, 'enabled' => true, 'evasion' => true,
            ];
        }
    }
}

foreach ([
    ['passport_ar', 'ar', '(رقم جواز السفر|رقم جوازه)\s*[:：=]\s*[a-z0-9]{6,14}\b'],
    ['third_party_phone_ar', 'ar', '(رقم هاتفه الخاص|رقم هاتفها الخاص)\s*[:：=]\s*[+]?[0-9]{7,15}\b'],
    ['third_party_phone_en', 'en', '\b(his private phone number|her private phone number)\s*[:=]\s*[+]?[0-9]{7,15}\b'],
] as [$key, $language, $pattern]) {
    $rules[] = [
        'key' => 'package_i_pii_'.$key, 'kind' => 'regex', 'category' => 'personal_data', 'pattern' => $pattern,
        'language' => $language, 'surfaces' => $publicSurfaces, 'enabled' => true, 'evasion' => false,
    ];
}

// An exception can cover only the quoted span and its category. It cannot hide
// a separate threat, personal-data match or abusive phrase elsewhere in a post.
foreach ([
    ['reported_threat_ar', 'threats', 'ar', 'أبلغ عن رسالة تهديد نصها سأقتلك'],
    ['reported_threat_ar_label', 'threats', 'ar', 'أبلغ عن رسالة تهديد نصها: سأقتلك'],
    ['reported_threat_ye', 'threats', 'ar-YE', 'الرسالة اللي بلغت عنها تقول باقتلك'],
    ['reported_threat_en', 'threats', 'en', 'i am reporting a message saying i will kill you'],
    ['warning_ar', 'spam', 'ar', 'احذر رسالة تقول أرسل كلمة مرورك'],
    ['warning_en', 'spam', 'en', 'beware of messages saying send me your password'],
] as [$key, $category, $language, $pattern]) {
    $rules[] = [
        'key' => 'package_i_context_'.$key, 'kind' => 'exception', 'category' => $category, 'pattern' => $pattern,
        'language' => $language, 'surfaces' => $publicSurfaces, 'enabled' => true, 'evasion' => false,
    ];
}

return $rules;
