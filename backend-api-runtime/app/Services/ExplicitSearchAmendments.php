<?php

namespace App\Services;

/** Reconcile a successful model patch with clear, explicitly stated search facts. */
class ExplicitSearchAmendments
{
    private const SPECIFICATION_UNITS = [
        'min_bedrooms' => ['(?:غرف(?:ه)?(?:\s*نوم)?)', '(?:غرفتين|غرفتان)'],
        'min_bathrooms' => ['(?:حمامات|حمام|دورات?\s*مياه|دوره\s*مياه)', '(?:حمامين|حمامان)'],
    ];

    private const BUDGET_FIELDS = ['min_price', 'max_price', 'currency'];

    private const BUDGET_BOUNDS = [
        'max_price' => '(?:ب?(?:ال)?حد\s+(?:ال)?اقصي|لا\s+(?:يزيد|تزيد)\s+عن|لا\s+يتجاوز|حتي|اقل\s+من)',
        'min_price' => '(?:ب?(?:ال)?حد\s+(?:ال)?ادني|لا\s+(?:يقل|تقل)\s+عن|(?:اكثر|اكبر)\s+من)',
    ];

    public function __construct(private readonly ArabicListingNumber $numbers) {}

    public function completeDetails(string $details): ?array
    {
        $details = rtrim(trim(ArabicListingNumber::normalize($details)), ' .');
        $number = $this->numbers->pattern();
        $clauses = [];
        foreach (self::SPECIFICATION_UNITS as [$unit, $dual]) {
            $clauses[] = '(?:(?:فيها|فيه|مع)\s+)?(?:'.$number.'\s*'.$unit.'|'.$dual.')';
        }
        foreach (self::BUDGET_BOUNDS as $bound) {
            $clauses[] = $this->budgetPattern($bound).'(?:\s+شهريا)?';
        }
        // Every word must be part of a supported clause before applying a direct search.
        $count = preg_match_all('/\G(?:\A|\s+)(?:و\s*)?(?:'.implode('|', $clauses).')(?=\s|\z)/u', $details, $matches);
        if (! $count || implode('', $matches[0]) !== $details) {
            return null;
        }
        $fields = $this->reconcile($details, ['set' => [], 'remove' => []])['set'];
        return count(array_diff_key($fields, ['currency' => true])) === $count ? $fields : null;
    }

    public function reconcile(string $message, array $patch): array
    {
        $text = ArabicListingNumber::normalize($message);
        // Adding rooms or a budget never authorizes an incidental type change.
        $typeWords = '(?:(?:ال)?(?:نوع|انواع|شقه|شقق|منزل|منازل|بيت|بيوت|فيلا|فلل|فيلات|عماره|عمارات|عمائر|ارض|اراضي|مزرعه|مزارع|محل|محلات|دكان|مكتب|مكاتب)|apartment|house|villa|building|land|farm|shop|office|types?)';
        if (!preg_match('/(?<!\pL)(?:و)?'.$typeWords.'(?:ا)?(?!\pL)|(?<!\pL)(?:ال)?(?:دور|طابق)\s+(?:كامل|كاملا|بالكامل)(?!\pL)/iu', $text)) {
            unset($patch['set']['type'], $patch['set']['types']);
            $patch['remove'] = array_values(array_diff($patch['remove'], ['type', 'types']));
        }
        // Ambiguous alternatives and questions remain model-led. This is not
        // a literal fallback and cannot turn a provider failure into success.
        if (preg_match('/[?؟]|(?<!\pL)(?:هل|ليش|لماذا|كيف|ربما|تقصد|او|ام)(?!\pL)/u', $text)) return $patch;

        $facts = [];
        foreach (self::SPECIFICATION_UNITS as $key => [$unit, $dual]) {
            $count = $this->count($text, $unit, $dual);
            if ($count !== null) $facts[$key] = $count;
        }
        $budget = $this->budget($text);
        if ($budget !== [] || ($facts !== [] && ! $this->hasBudgetCue($text))) {
            // Keep existing prices and currency unless the follow-up requests
            // a budget change. A room or bathroom count is not a price.
            foreach (self::BUDGET_FIELDS as $key) {
                unset($patch['set'][$key]);
            }
            $patch['remove'] = array_values(array_diff($patch['remove'], self::BUDGET_FIELDS));
        }
        foreach ($facts + $budget as $key => $value) {
            $patch['remove'] = array_values(array_diff($patch['remove'], [$key]));
            $patch['set'][$key] = $value;
        }
        return $patch;
    }

    /** Keep explicit user constraints when a valid JSON response has unsupported claims. */
    public function ground(string $message, array $patch, ?string $currency): array
    {
        $text = mb_strtolower(ArabicListingNumber::normalize($message));
        $cues = [
            'type' => 'نوع|شقه|شقق|بيت|منزل|فيلا|فلل|عماره|عمائر|ارض|اراضي|مزرعه|محل|دكان|مكتب|دور',
            'purpose' => 'غرض|بيع|شرا|ايجار|استاجر',
            'search' => 'موقع|مكان|منطقه|محافظه|مدينه|مديريه|حي|عنوان',
            'currency' => 'عمله|ريال|دولار|سعودي|yer|sar|usd',
            'min_price' => 'سعر|قيمه|ميزانيه|ايجار|حد|ريال|دولار',
            'max_price' => 'سعر|قيمه|ميزانيه|ايجار|حد|ريال|دولار',
            'min_area_m2' => 'مساحه|متر|لبنه|لبن|قصبه',
            'max_area_m2' => 'مساحه|متر|لبنه|لبن|قصبه',
            'min_bedrooms' => 'غرف|نوم', 'min_bathrooms' => 'حمام|مياه',
            'floor_number' => 'دور|طابق', 'unit_occupies_entire_floor' => 'دور|طابق',
            'has_parking' => 'موقف|مواقف|جراج|كراج', 'min_parking_spaces' => 'موقف|مواقف|سيار',
            'building_facade' => 'واجهه|شمال|جنوب|شرق|غرب',
            'has_separate_majlis' => 'مجلس', 'has_majlis_bathroom' => 'مجلس|حمام',
            'land_use' => 'سكن|تجار|زراع|استخدام',
            'min_street_width' => 'شارع|عرض', 'has_yard' => 'حوش|فناء',
            'min_office_rooms' => 'مكتب|غرف', 'farm_water_source' => 'ماء|مياه|بير|بئر|ري',
            'farm_crop_type' => 'محصول|زراع|مزرعه|شجر', 'has_section_elevator' => 'مصعد',
            'min_floors' => 'طوابق|طابق|ادوار|دور', 'min_total_units' => 'وحده|وحدات|شقه|شقق',
            'min_shop_openings' => 'فتح|واجهه',
        ];
        $cues['types'] = $cues['type'];
        $typeLabels = [
            'apartment' => 'شقه|شقق|دور|طابق', 'house' => 'بيت|بيوت|منزل|منازل',
            'villa' => 'فيلا|فلل|فيلات', 'building' => 'عماره|عمائر|مبني', 'land' => 'ارض|اراضي',
            'farm' => 'مزرعه|مزارع', 'shop' => 'محل|محلات|دكان', 'office' => 'مكتب|مكاتب',
        ];
        preg_match_all('/(?<![\pL\d.])'.$this->numbers->pattern().'(?![\pL\d.])/u', $text, $numbers);
        $amounts = array_values(array_filter(array_map($this->numbers->parse(...), $numbers[0]), static fn ($n) => $n !== null));
        preg_match_all('/(?<!\pL)(?:'.ExplicitListingFacts::CURRENCY_UNIT.'|yer_new|yer|sar|usd)(?!\pL)/u', $text, $mentions);
        $currencies = array_unique(array_map(static fn (string $unit) => match ($unit) {
            'yer_new', 'yer', 'sar', 'usd' => strtoupper($unit),
            default => ExplicitListingFacts::currencyCode($unit, $currency ?? 'YER'),
        }, $mentions[0]));
        foreach ($patch['set'] as $field => $value) {
            if ($value === null) {
                $patch['remove'][] = $field;
                unset($patch['set'][$field]);
                continue;
            }
            if ($field === 'search') {
                $keyword = trim((string) $value);
                $literal = preg_quote(ArabicListingNumber::normalize($keyword), '/');
                if ($keyword === '' || ! preg_match('/(?<!\pL)'.$literal.'(?!\pL)/ui', $text)) unset($patch['set'][$field]);
            } elseif (in_array($field, ['type', 'types'], true)) {
                $types = array_filter((array) $value, static fn (string $type) =>
                    preg_match('/(?:'.($typeLabels[$type] ?? '(?!)').')/u', $text) === 1);
                if ($types === []) unset($patch['set'][$field]);
                elseif ($field === 'types') $patch['set'][$field] = array_values($types);
            } elseif ($field === 'currency') {
                if ($currencies !== [$value]) unset($patch['set'][$field]);
            } elseif ($field === 'purpose') {
                $sale = preg_match('/بيع|شرا/u', $text);
                $rent = preg_match('/ايجار|استاجر/u', $text);
                if ($sale === $rent || ($sale && $value !== 'sale') || ($rent && $value !== 'rent')) unset($patch['set'][$field]);
            } elseif (! preg_match('/(?:'.$cues[$field].')/u', $text)
                || ((str_starts_with($field, 'min_') || str_starts_with($field, 'max_'))
                    && ! in_array((float) $value, $amounts, true))) {
                unset($patch['set'][$field]);
            }
        }
        $patch['remove'] = array_values(array_unique(array_filter($patch['remove'], static function (string $field) use ($text, $cues): bool {
            return preg_match('/(?:الغ|احذف|ازل|شيل|استبعد|بدون|ما\s*اشتي)[^،؛.!؟]{0,32}(?:'.$cues[$field].')/u', $text) === 1;
        })));

        // اليمن has several different libna conventions. Convert only an
        // expressly named unit using the same approved listing schema.
        if (preg_match_all('/(?:اقل\s+من|اكثر\s+من|لا\s+تقل\s+عن|لا\s+تزيد\s+عن|من|حتي|الي)\s+('.$this->numbers->pattern().')\s*(?:لبنه|لبن)\s*(صنعانيه|ذماريه)/u', $text, $limits, PREG_SET_ORDER)) {
            $units = app(DynamicPropertySchema::class)->definition()['area_units_to_sqm'];
            foreach ($limits as [$match, $number, $unit]) {
                $amount = $this->numbers->parse($number);
                if ($amount === null) continue;
                $max = preg_match('/^(?:اقل\s+من|لا\s+تزيد\s+عن|حتي|الي)(?!\pL)/u', $match);
                $key = $max ? 'max_area_m2' : 'min_area_m2';
                $patch['set'][$key] = round($amount * $units[$unit === 'صنعانيه' ? 'libna_sanaani' : 'libna_dhamari'], 2);
            }
        } elseif (preg_match('/لبنه|لبن|قصبه/u', $text)) {
            unset($patch['set']['min_area_m2'], $patch['set']['max_area_m2']);
        }
        return $patch;
    }

    private function hasBudgetCue(string $text): bool
    {
        if (preg_match('/(?<!\pL)(?:[وبفل]{0,2})(?:ال)?(?:سعر|اسعار|ايجار|ميزانيه|تكلفه|قيمه|مبلغ|قيمتها|سعرها|فلوس|عمله|ريال|ريالات|دولار|دولارات|سعودي|ارخص|اغلي|ادفع|budget|price|currency|rent|yer|usd|sar)(?!\pL)|[$€£]/iu', $text)) {
            return true;
        }

        // An independent number may be a short price follow-up. Exclude
        // digits and number words already attached to rooms or bathrooms.
        $number = $this->numbers->pattern();
        foreach (self::SPECIFICATION_UNITS as [$unit, $dual]) {
            $text = preg_replace('/(?<![-\pL\d.])(?:و\s*)?'.$number.'\s*'.$unit.'(?!\pL)|(?<!\pL)(?:و)?'.$dual.'(?!\pL)/u', ' ', $text);
        }

        return preg_match('/(?<![\pL\d])(?:و)?'.$number.'(?![\pL\d])/u', $text) === 1;
    }

    private function negated(string $prefix): bool
    {
        return preg_match('/(?:بدون|ليس(?:ت)?|غير|مو|مش|الغ|الغي|الغاء|ازل|ازاله|احذف|حذف|شيل|استبعد|لا(?:\s+اريد)?)\s+(?:\pL+\s+){0,2}$/u', $prefix) === 1;
    }

    private function count(string $text, string $unit, string $dual): ?int
    {
        $number = $this->numbers->pattern();
        $matches = [];
        $total = preg_match_all('/(?<![-\pL\d.])(?:و\s*)?('.$number.')\s*'.$unit.'(?!\pL)/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($total === 1) {
            $match = $matches[0];
            if ($this->negated(substr($text, 0, $match[0][1]))) return null;
            $tail = substr($text, $match[0][1] + strlen($match[0][0]));
            if (preg_match('/^\s*(?:الي|حتي|[-–])\s*'.$number.'\s*'.$unit.'/u', $tail)) return null;
            $value = $this->numbers->parse($match[1][0]);
            return $value !== null && $value >= 1 && $value <= 50 && floor($value) === $value ? (int) $value : null;
        }
        if ($total !== 0 || preg_match_all('/(?<!\pL)(?:و)?'.$dual.'(?!\pL)/u', $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) !== 1) return null;
        return $this->negated(substr($text, 0, $matches[0][0][1])) ? null : 2;
    }

    private function budgetPattern(string $bound): string
    {
        $gap = '(?:\s+(?:للسعر|للايجار|للميزانيه|السعر|الايجار|الشهري|شهريا|الميزانيه)){0,4}\s*[:=]?\s*';
        $currency = '('.ExplicitListingFacts::CURRENCY_UNIT.')';
        return $bound.$gap.'('.$this->numbers->pattern().')\s*'.$currency;
    }

    private function budget(string $text): array
    {
        $facts = []; $currencies = [];
        foreach (self::BUDGET_BOUNDS as $key => $bound) {
            $total = preg_match_all('/(?<!\pL)(?:و)?'.$this->budgetPattern($bound).'(?!\pL)/u',
                $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            if ($total > 1) return [];
            if ($total !== 1) continue;
            $match = $matches[0]; $prefix = substr($text, 0, $match[0][1]);
            if ($this->negated($prefix) || preg_match('/(?:مقدم|تامين|سعي|عموله|ضمان)\s*(?:\pL+\s+){0,2}$/u', $prefix)) continue;
            $amount = $this->numbers->parse($match[1][0]);
            if ($amount === null) continue;
            $facts[$key] = $amount;
            $currencies[] = ExplicitListingFacts::currencyCode($match[2][0]);
        }
        if ($facts === [] || count(array_unique($currencies)) !== 1) return [];
        $facts['currency'] = $currencies[0];
        return $facts;
    }
}
