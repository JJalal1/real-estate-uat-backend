<?php

namespace App\Services;

use App\Models\Governorate;

/** Completes only unambiguous, explicitly labelled facts; never guesses missing data. */
class ExplicitListingFacts
{
    public const CURRENCY_UNIT = '(?:(?:ال)?ريال(?:\s+(?:ال)?سعودي|(?:\s+(?:ال)?يمني)?(?:\s+(?:ال)?(?:جديد|قديم))?)|دولار|سعودي)';

    public function __construct(private readonly ArabicListingNumber $numbers) {}

    public function extract(string $message, string $defaultCurrency = 'YER'): array
    {
        $text = ArabicListingNumber::normalize($message);
        $fields = [];
        $types = ['apartment'=>'شقه', 'house'=>'(?:منزل|بيت)', 'villa'=>'فيلا', 'building'=>'عماره',
            'land'=>'ارض', 'farm'=>'مزرعه', 'shop'=>'محل', 'office'=>'مكتب'];
        $found = [];
        foreach ($types as $key => $pattern) if ($this->positive($pattern, $text)) $found[] = $key;
        if (count($found) === 1) $fields['type'] = $found[0];
        $sale = $this->positive('(?:للبيع|بيع)', $text);
        $rent = $this->positive('(?:للايجار|ايجار|للتاجير|للاجار)', $text);
        if ($sale xor $rent) $fields['purpose'] = $rent ? 'rent' : 'sale';

        $places = [];
        foreach (Governorate::query()->where('is_active', true)->pluck('name_ar') as $place) {
            $normalized = preg_quote(ArabicListingNumber::normalize($place), '/');
            if ($this->positive('(?:في|محافظه|مدينه)\s+'.$normalized, $text)) $places[] = $place;
        }
        if (count($places) === 1) $fields['governorate'] = $places[0];

        $number = $this->numbers->pattern();
        foreach (['district'=>'(?:حي|الحي|منطقه)', 'street'=>'(?:شارع|الشارع)'] as $key => $label) {
            $stop = '(?=$|[\n،,؛.]|\s+(?:'.$number.'\s+(?:غرف|حمام)|يوجد|ويوجد|بدون|مطلوب|السعر|الايجار|بمساحه|المساحه|نسبه|ونسبه))';
            if (preg_match_all('/(?<!\pL)'.$label.'\s*[:=]?\s*([\pL\d][\pL\d ]{0,99}?)'.$stop.'/u', $text, $matches, PREG_SET_ORDER) === 1 && !$this->negated($text, $matches[0][0])) {
                $value = trim($matches[0][1]);
                if (!preg_match('/(?<!\pL)(?:او|ام)(?!\pL)/u', $value)) $fields[$key] = $this->originalPhrase($value, $message);
            }
        }
        foreach (['bedrooms'=>'(?:غرف(?:ه)?(?:\s*نوم)?)', 'bathrooms'=>'(?:حمامات|حمام|دورات?\s*مياه|دوره\s*مياه)'] as $key => $unit) {
            $value = $this->one('/(?<![-\pL\d.])(?:و\s*)?('.$number.')\s*'.$unit.'(?!\pL)/u', $text);
            if ($value !== null && $value >= 1 && $value <= 50 && floor($value) === $value) $fields[$key] = (int) $value;
        }
        // Dual nouns explicitly carry the count even without a separate number.
        foreach (['bedrooms'=>'غرفتين|غرفتان', 'bathrooms'=>'حمامين|حمامان'] as $key => $noun) {
            if (!isset($fields[$key]) && $this->positive('(?:'.$noun.')', $text)) $fields[$key] = 2;
        }
        if (in_array($fields['type'] ?? '', ['house','building'], true)) {
            $floors=$this->one('/(?<![-\pL\d.])('.$number.')\s*(?:ادوار|طوابق)(?!\pL)/u',$text);
            $labelled=$this->one('/عدد\s*(?:الادوار|الطوابق)\s*[:=]?\s*('.$number.')(?!\pL|\d)/u',$text);
            if ($floors===null || $labelled===null || $floors===$labelled) $floors ??= $labelled;
            else $floors=null;
            if ($floors!==null && $floors>=1 && $floors<=50 && floor($floors)===$floors) {
                $fields['floors_count']=(int)$floors;
                $units=$this->one('/في\s*كل\s*(?:دور|طابق)\s*[:=]?\s*('.$number.')\s*(?:وحدات|وحده|شقق|شقه)(?!\pL)/u',$text);
                $after=$this->one('/(?<![-\pL\d.])('.$number.')\s*(?:وحدات|وحده|شقق|شقه)\s*(?:في\s*كل|لكل)\s*(?:دور|طابق)(?!\pL)/u',$text);
                if ($units===null || $after===null || $units===$after) $units ??= $after;
                else $units=null;
                if ($units===null && $this->positive('(?:شقتان|شقتين|وحدتان|وحدتين)\s*في\s*كل\s*(?:دور|طابق)',$text)) $units=2.0;
                if ($units!==null && $units>=1 && $units<=100 && floor($units)===$units) $fields['units_per_floor']=array_fill(0,(int)$floors,(int)$units);
            }
        }
        if (($fields['type'] ?? '')==='shop') {
            $openings=$this->one('/(?<![-\pL\d.])('.$number.')\s*(?:فتحات|فتحه)(?!\pL)/u',$text);
            if ($openings!==null && $openings>=1 && $openings<=100 && floor($openings)===$openings) $fields['shop_openings']=(int)$openings;
        }
        if (preg_match_all('/(?<!\pL)(?:و)?(?:ال)?(?:دور|طابق)\s*(\d+|(?:ال)?(?:اول|ثاني|ثالث|رابع|خامس|سادس|سابع|ثامن|تاسع|عاشر|ارضي))(?!\pL|\d)/u', $text, $m) === 1
            && !$this->negated($text, $m[0][0]) && !$this->alternativeAfter($text, $m[0][0])) {
            $floor = $m[1][0];
            if (!ctype_digit($floor) && !str_starts_with($floor, 'ال')) $floor = 'ال'.$floor;
            $fields['floor_number'] = app(DynamicPropertySchema::class)->normalizeFloor($floor);
        }
        $unit = $this->unitNumber($message);
        if ($unit !== null) $fields['unit_number'] = $unit;
        foreach (['has_parking'=>'موقف(?:\s*سيارات)?'] as $key => $word) {
            $no = preg_match('/(?:بدون|لا\s*يوجد|لا\s*يتوفر|ما\s*في)\s*'.$word.'/u', $text);
            $yes = $this->positive('(?:يوجد|يتوفر|مع)\s*'.$word, $text);
            if ($no && !$yes) $fields[$key] = false;
            elseif ($yes && !$no) $fields[$key] = true;
        }
        foreach (['price'=>'(?:سعر البيع|السعر)', 'monthly_rent'=>'(?:الايجار الشهري|الايجار|الاجار)'] as $key => $label) {
            if (preg_match_all('/(?<!\pL)'.$label.'\s*[:=]?\s*('.$number.')(?:\s*('.self::CURRENCY_UNIT.'))?(?!\pL|\d)/u', $text, $m, PREG_SET_ORDER) !== 1) continue;
            $match = $m[0];
            if ($this->negated($text, $match[0]) || $this->alternativeAfter($text, $match[0])) continue;
            $value = $this->numbers->parse($match[1]);
            if ($value === null) continue;
            if ($key === 'monthly_rent' && empty($match[2]) && !preg_match('/الف|مليون|الشهري|[:=]/u', $match[0])) continue;
            $target = $key === 'price' && ($fields['purpose'] ?? '') === 'rent' ? 'monthly_rent' : $key;
            if (isset($fields[$target]) && $fields[$target] !== $value) { unset($fields[$target]); continue; }
            $fields[$target] = $value;
            $fields['currency'] = empty($match[2]) ? $defaultCurrency : self::currencyCode($match[2], $defaultCurrency);
        }
        // A single requested currency amount in an explicitly rental brief is
        // the quoted rent. Never use an unlabelled number, advance/deposit,
        // alternative amount or a brief whose sale/rent purpose is unclear.
        if (($fields['purpose'] ?? '') === 'rent' && !isset($fields['monthly_rent'])
            && preg_match_all('/(?<!\pL)(?:و)?(?:المطلوب|مطلوب)\s*[:=]?\s*('.$number.')\s*('.self::CURRENCY_UNIT.')(?!\pL)/u', $text, $m, PREG_SET_ORDER) === 1) {
            $match = $m[0];
            $tail = mb_substr($text, mb_strpos($text, $match[0]) + mb_strlen($match[0]));
            $prefix = mb_substr($text, 0, mb_strpos($text, $match[0]));
            if (!$this->negated($text, $match[0]) && !$this->alternativeAfter($text, $match[0])
                && !preg_match('/(?:مقدم|تامين|ضمان|سعي|عموله)\s*$/u', $prefix)
                && !preg_match('/^\s*(?:مقدم|تامين|ضمان|سعي|عموله|لـ?\s*'.$number.'\s*(?:اشهر|شهور|شهر))(?!\pL)/u', $tail)) {
                $amount = $this->numbers->parse($match[1]);
                if ($amount !== null) {
                    $fields['monthly_rent'] = $amount;
                    $fields['currency'] = empty($match[2]) ? $defaultCurrency : self::currencyCode($match[2], $defaultCurrency);
                }
            }
        }
        $area = $this->one('/المساحه\s*[:=]?\s*('.$number.')\s*(?:متر مربع|متر|م²|م2)(?!\pL|\d)/u', $text);
        if ($area !== null) { $fields['area_value'] = $area; $fields['area_unit'] = 'sqm'; }

        $conditions = [];
        foreach (['advance'=>'(?:ايجار\s*)?مقدم', 'duration'=>'(?:مده(?:\s*(?:العقد|الايجار))?)'] as $kind => $label) {
            $months = $this->one('/(?<!\pL)'.$label.'\s*[:=]?\s*('.$number.')\s*(?:اشهر|شهور|شهر)(?!\pL)/u', $text);
            if ($kind === 'advance') {
                $suffixMonths = $this->one('/(?<!\pL)(?:ايجار\s*)?('.$number.')\s*(?:اشهر|شهور|شهر)\s*مقدم(?!\pL)/u', $text);
                $months = $months !== null && $suffixMonths !== null && $months !== $suffixMonths ? null : ($months ?? $suffixMonths);
            }
            if ($months !== null && $months >= 1 && $months <= 24 && floor($months) === $months) $conditions[] = ['kind'=>$kind, 'months'=>(int)$months];
        }
        if ($this->positive('(?:ضمانه\s*تجاريه|ضامن\s*تجاري|كفيل)', $text)) $conditions[] = ['kind'=>'guarantor'];
        if ($conditions !== []) $fields['rental_conditions'] = $conditions;
        $feeNumber = '(?:'.$number.'|صفر)';
        $rate = $this->one('/(?<!\pL)(?:و)?(?:نسبه\s*)?(?:السعي|العموله)\s*[:=]?\s*('.$feeNumber.')\s*(?:%|بالمئه)(?!\pL)/u', $text, true);
        if ($rate !== null) { $fields['sai_amount_type']='percentage'; $fields['broker_sai_rate_percent']=$rate; }
        $feePattern = '/(?<!\pL)(?:و)?(?:مبلغ\s*)?(?:السعي|العموله)\s*[:=]?\s*('.$feeNumber.')\s*('.self::CURRENCY_UNIT.')(?!\pL)/u';
        if ($rate === null && preg_match_all($feePattern, $text, $fees, PREG_SET_ORDER) === 1) {
            $match = $fees[0];
            $fee = $this->numbers->parse($match[1], true);
            $currency = self::currencyCode($match[2], $defaultCurrency);
            if ($fee !== null && !$this->negated($text, $match[0]) && !$this->alternativeAfter($text, $match[0])
                && (!isset($fields['currency']) || $fields['currency'] === $currency)) {
                $fields['sai_amount_type'] = 'fixed';
                $fields['fixed_sai_amount'] = $fee;
                $fields['currency'] = $currency;
            }
        }
        return $fields;
    }

    /** Unit identity needs its own explicit label; a floor is never a unit. */
    public function unitNumber(string $message): ?string
    {
        $text = ArabicListingNumber::normalize($message);
        $numberLabel = '(?<!\pL)(?:و)?(?:رقم\s+(?:ال)?(?:شقه|وحده)|(?:ال)?(?:شقه|وحده)\s+رقم)';
        $positionLabel = '(?<!\pL)(?:و)?(?:موضع|موقع)\s+(?:ال)?(?:شقه|وحده)';
        // Multiple labels may describe alternatives or different units. Do not
        // decide which identity should replace the advertiser's current value.
        if (preg_match_all('/(?:'.$numberLabel.'|'.$positionLabel.')/u', $text) !== 1) return null;

        $identifier = '(?:[A-Za-z]{1,8}-?[0-9]{1,12}[A-Za-z]{0,4}(?:-[A-Za-z0-9]{1,8})?|[0-9]{1,12})';
        $position = '(?:جهه\s+)?(?:اليمين|اليسار|اليمني|اليسري|الوسطي|الاماميه|الخلفيه|الشرقيه|الغربيه|الشماليه|الجنوبيه|يمين|يسار|وسط|امام|خلف)';
        foreach ([[$numberLabel, $identifier, false], [$positionLabel, $position, true]] as [$label, $value, $isPosition]) {
            if (!preg_match('/'.$label.'\s*[:=]?\s*('.$value.')(?=$|[\s،,؛.!؟?])/u', $text, $match, PREG_OFFSET_CAPTURE)) continue;
            $whole = $match[0][0];
            $prefix = substr($text, 0, $match[0][1]);
            $tail = substr($text, $match[0][1] + strlen($whole));
            if ($this->negated($text, $whole) || $this->alternativeAfter($text, $whole)
                || preg_match('/(?:هل|ربما|لعل)(?:\s+\pL+){0,2}\s*$/u', $prefix)
                || preg_match('/(?:لا\s+(?:يوجد|نعرف|اعرف)|لم\s+(?:يحدد|يتحدد)|(?:ليس(?:ت)?|ما)\s+(?:لدي|لدينا|عندي|عندنا))\s*$/u', $prefix)
                || preg_match('/^\s*(?:[?؟]|\.\s*[0-9]|(?:و\s*)?[0-9])/u', $tail)
                || preg_match('/^\s*[,،؛;]\s*(?:و\s*)?[0-9]/u', $tail)
                || preg_match('/^\s*[,،؛;]?\s*(?:او|ام|الي|حتي|[-–\/]|(?:غير|ليس(?:ت)?|مو|مش)\s*(?:مؤكد|معروف|محدد|صحيح|متاكد|معلوم)(?:ه)?)(?!\pL)/u', $tail)) return null;
            $unit = $match[1][0];
            if (mb_strlen($unit) > 64) return null;
            return $isPosition ? $this->originalPhrase($unit, $message) : $unit;
        }
        return null;
    }

    public static function currencyCode(string $unit, string $context = 'YER'): string
    {
        return match (true) { str_contains($unit, 'دولار')=>'USD', str_contains($unit, 'سعودي')=>'SAR', str_contains($unit, 'جديد')=>'YER_NEW', str_contains($unit, 'قديم')=>'YER', default=>$context === 'YER_NEW' ? 'YER_NEW' : 'YER' };
    }

    /** A listing and its fixed fee use one currency, without exchange-rate conversions. */
    public function hasMixedCurrencies(string $message, string $context = 'YER'): bool
    {
        preg_match_all('/'.self::CURRENCY_UNIT.'/u', ArabicListingNumber::normalize($message), $units);
        return count(array_unique(array_map(fn ($unit) => self::currencyCode($unit, $context), $units[0]))) > 1;
    }

    private function one(string $pattern, string $text, bool $allowZero = false): ?float
    {
        if (preg_match_all($pattern, $text, $matches, PREG_SET_ORDER) !== 1 || $this->negated($text, $matches[0][0]) || $this->alternativeAfter($text, $matches[0][0])) return null;
        return $this->numbers->parse($matches[0][1], $allowZero);
    }

    private function originalPhrase(string $value, string $message): string
    {
        preg_match_all('/[\pL\pM\d]+/u', $message, $matches);
        $count = count(explode(' ', $value));
        for ($i = 0; $i + $count <= count($matches[0]); $i++) {
            $candidate = implode(' ', array_slice($matches[0], $i, $count));
            if (ArabicListingNumber::normalize($candidate) === $value) return $candidate;
        }
        return $value;
    }

    private function negated(string $text, string $match): bool
    {
        $offset = mb_strpos($text, $match);
        return preg_match('/(?:ليس(?:ت)?|غير|بدون|مو|مش|لا|او|ام)\s*$/u', mb_substr($text, 0, $offset));
    }

    private function alternativeAfter(string $text, string $match): bool
    {
        $tail = mb_substr($text, mb_strpos($text, $match) + mb_strlen($match));
        return preg_match('/^\s*(?:او|ام|الي|حتي|[-–])(?!\pL)/u', $tail);
    }

    private function positive(string $pattern, string $text): bool
    {
        preg_match_all('/(?<!\pL)(?:و)?(?:'.$pattern.')(?!\pL)/u', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as $match) {
            $prefix = substr($text, 0, $match[1]);
            if (!preg_match('/(?:ليس(?:ت)?|غير|بدون|مو|مش|لا)\s*$/u', $prefix)) return true;
        }
        return false;
    }
}

