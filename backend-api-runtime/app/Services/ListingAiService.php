<?php

namespace App\Services;

use App\Models\Property;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ListingAiService
{
    public const LABELS = ['title' => 'العنوان', 'type' => 'نوع العقار', 'purpose' => 'الغرض', 'address' => 'الموقع',
        'price' => 'السعر', 'monthly_rent' => 'الإيجار الشهري', 'area_value' => 'المساحة',
        'bedrooms' => 'غرف النوم', 'bathrooms' => 'دورات المياه', 'floor_number' => 'الدور',
        'floors_count'=>'عدد الأدوار', 'units_per_floor'=>'الوحدات في كل دور', 'shop_openings'=>'عدد الفتحات', 'has_parking' => 'موقف', 'building_facade' => 'الواجهة',
        'unit_occupies_entire_floor' => 'نطاق الوحدة', 'sai_amount_type'=>'نوع السعي', 'broker_sai_rate_percent'=>'نسبة السعي', 'fixed_sai_amount'=>'مبلغ السعي', 'rental_conditions'=>'شروط الإيجار'];
    public const TYPES = ['apartment' => 'شقة', 'house' => 'منزل', 'villa' => 'فيلا', 'building' => 'عمارة',
        'land' => 'أرض', 'farm' => 'مزرعة', 'shop' => 'محل', 'office' => 'مكتب'];
    public const FACADES = ['north' => 'شمالية', 'south' => 'جنوبية', 'east' => 'شرقية', 'west' => 'غربية',
        'northeast' => 'شمالية شرقية', 'northwest' => 'شمالية غربية', 'southeast' => 'جنوبية شرقية',
        'southwest' => 'جنوبية غربية', 'multiple' => 'متعددة'];
    public const UNITS = ['sqm' => 'م²', 'libna_sanaani' => 'لبنة صنعاني', 'libna_dhamari' => 'لبنة ذماري',
        'qasaba_taizi_ashari' => 'قصبة تعزي عشاري', 'qasaba_taizi_hadawi' => 'قصبة تعزي هدوي', 'qasaba_ibbi' => 'قصبة إبي'];

    public function __construct(private readonly GeminiClient $gemini) {}

    public function rules(): array
    {
        $r = ['title' => ['nullable', 'string', 'max:160'], 'type' => ['nullable', Rule::in(array_keys(self::TYPES))],
            'purpose' => ['nullable', Rule::in(['sale', 'rent'])], 'currency' => ['nullable', Rule::in(PropertySaiService::SALE_CURRENCIES)],
            'area_unit' => ['nullable', Rule::in(array_keys(self::UNITS))], 'building_facade' => ['nullable', Rule::in(array_keys(self::FACADES))],
            'tenure_type' => ['nullable', Rule::in(['freehold', 'waqf'])],
            'floor_number' => ['nullable', 'string', 'max:32'], 'unit_number' => ['nullable', 'string', 'max:64']];
        foreach (['address', 'governorate', 'district', 'street'] as $key) $r[$key] = ['nullable', 'string', 'max:240'];
        foreach (['price', 'monthly_rent', 'area_value'] as $key) $r[$key] = ['nullable', 'numeric', 'gt:0', 'max:1000000000000'];
        foreach (['bedrooms', 'bathrooms'] as $key) $r[$key] = ['nullable', 'integer', 'between:1,50'];
        foreach (['has_parking', 'unit_occupies_entire_floor'] as $key) $r[$key] = ['nullable', 'boolean'];
        $r['sai_amount_type']=['nullable',Rule::in(['percentage','fixed'])];
        $r['broker_sai_rate_percent']=['nullable','numeric','between:0,100'];
        $r['fixed_sai_amount']=['nullable','numeric','between:0,1000000000000'];
        $r['rental_conditions']=['nullable','array','max:8'];
        $r['has_elevator']=['nullable','boolean']; // legacy accepted, stripped by schema
        $r['floors_count']=['nullable','integer','between:1,50'];
        $r['units_per_floor']=['nullable','array','max:50'];
        $r['units_per_floor.*']=['integer','between:1,100'];
        $r['shop_openings']=['nullable','integer','between:1,100'];
        return $r + CategoryListingFeatures::listingRules();
    }

    public function facts(array $input): array
    {
        if (array_diff(array_keys($input), array_keys($this->rules())) !== []) {
            throw ValidationException::withMessages(['facts' => ['يقبل المساعد مواصفات الإعلان فقط.']]);
        }
        $facts=Validator::make($input,$this->rules())->validate();
        if (isset($facts['rental_conditions'])) $facts['rental_conditions']=app(RentalConditionService::class)->normalize($facts['rental_conditions']);
        $schema = app(DynamicPropertySchema::class);
        return $schema->validateStructure($schema->validateApartmentFloor($schema->facts($facts), 'facts.floor_number'));
    }

    /** Only propose commission that can be checked against the same listing and currency. */
    public function reviewableSai(array $fields, array $current = [], int $version = 1): array
    {
        $terms = array_intersect_key($fields, array_flip(['sai_amount_type', 'fixed_sai_amount', 'broker_sai_rate_percent']));
        if ($terms === []) return $fields;
        $fixed = isset($terms['fixed_sai_amount']);
        $percentage = isset($terms['broker_sai_rate_percent']);
        $mode = $terms['sai_amount_type'] ?? ($fixed === $percentage ? null : ($fixed ? 'fixed' : 'percentage'));
        if ((isset($fields['currency']) && $fields['currency'] !== ($current['currency'] ?? 'YER'))
            || (isset($fields['purpose']) && $fields['purpose'] !== ($current['purpose'] ?? null))) {
            unset($current['price'], $current['monthly_rent']);
        }
        $context = ['sai_policy_version'=>$version] + $fields + $current;
        if (!in_array($mode, ['percentage', 'fixed'], true)
            || !isset($terms[$mode === 'fixed' ? 'fixed_sai_amount' : 'broker_sai_rate_percent'])
            || !app(PropertySaiService::class)->draftAmountFits($context, $mode)) {
            return array_diff_key($fields, $terms);
        }
        $fields['sai_amount_type'] = $mode;
        unset($fields[$mode === 'fixed' ? 'broker_sai_rate_percent' : 'fixed_sai_amount']);
        return $fields;
    }

    public function extract(string $message, array $current, ?array $literal = null, int $version = 1): array
    {
        $providerMessage = AiInputPrivacy::publicText($message, 5000);
        if ($providerMessage === '') $this->gemini->unavailable();

        // Field definitions guide extraction in the prompt. Laravel enforces
        // them without asking Gemini to compile the optional fields and lists.
        $properties = [];
        $extractable = array_diff_key($this->rules(), CategoryListingFeatures::listingRules());
        foreach (array_keys($extractable) as $key) if (!str_contains($key,'.') && $key !== 'has_elevator') $properties[$key] = ['type' => 'string'];
        foreach (['price','monthly_rent','area_value','broker_sai_rate_percent','fixed_sai_amount'] as $key) $properties[$key] = ['type'=>'number'];
        foreach (['bedrooms','bathrooms','floors_count','shop_openings'] as $key) $properties[$key] = ['type'=>'integer', 'minimum'=>1, 'maximum'=>$key === 'shop_openings' ? 100 : 50];
        $properties['units_per_floor']=['type'=>'array','items'=>['type'=>'integer','minimum'=>1,'maximum'=>100],'maxItems'=>50];
        foreach (['has_parking','unit_occupies_entire_floor'] as $key) $properties[$key] = ['type'=>'boolean'];
        foreach (['type'=>array_keys(self::TYPES), 'purpose'=>['sale','rent'], 'currency'=>PropertySaiService::SALE_CURRENCIES,
            'area_unit'=>array_keys(self::UNITS), 'building_facade'=>array_keys(self::FACADES),
            'tenure_type'=>['freehold','waqf'], 'sai_amount_type'=>['percentage','fixed']] as $key=>$values) $properties[$key]['enum']=$values;
        foreach (['governorate'=>'Explicit city/governorate, e.g. اب is إب.', 'district'=>'Explicit neighborhood only.',
            'street'=>'Street name without the شارع prefix.', 'bedrooms'=>'غرف or غرف نوم; ثلاث means 3.',
            'bathrooms'=>'حمامات or حمامين; اثنين means 2.', 'monthly_rent'=>'Monthly rent, including السعر for a rental ad. مئة ألف ريال means 100000 YER.',
            'broker_sai_rate_percent'=>'Explicit نسبة السعي percentage only, e.g. 100% is 100.'] as $key=>$description) $properties[$key]['description']=$description;
        $properties['rental_conditions']=['type'=>'array','maxItems'=>8,'items'=>['type'=>'object','additionalProperties'=>false,'properties'=>['kind'=>['type'=>'string','enum'=>RentalConditionService::KINDS],'months'=>['type'=>'integer','minimum'=>1,'maximum'=>24],'text'=>['type'=>'string','maxLength'=>300]],'required'=>['kind']]];
        $schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => [
            'fields' => ['type' => 'object', 'additionalProperties' => true]], 'required' => ['fields']];
        $result = $this->gemini->listingFields(
            'Read the ENTIRE Arabic listing brief and extract EVERY explicitly supplied fact, not just the property type. '
            .'Use current_facts only for resolving references. Do not repeat unmentioned values. Never invent specifications, identity, ownership, coordinates or approvals. '
            .'Do not add description. Commission fields may contain ONLY explicitly stated percentage or fixed amount, never calculate fees, splits, payer, financial terms or acceptance. Extract rental_conditions only when explicitly stated: advance/duration need months, guarantor/deposit have kind only, special has exact text. A whole floor is apartment + unit_occupies_entire_floor true. '
            .'price is the sale price; a monthly rental amount belongs in monthly_rent. Local amounts in ريال mean YER unless another currency is explicit. '
            .'For a building or house extract explicitly stated floors_count and units_per_floor as one integer per floor; repeat an explicitly uniform unit count for all explicitly stated floors. For a shop extract shop_openings. Never include an elevator field. Do not invent counts. '
            .'Do not infer a floor or apartment number for a whole building, house, villa, land or farm. '
            .'Prefer governorate, district and street components when explicitly named; never invent a missing address component. '
            .'Walk through purpose, location components, rooms, bathrooms, amenities, rent/sale amount, currency, rental requirements and explicit commission before returning. '
            .'Arabic number words are amounts: ثلاث غرف = bedrooms 3; اثنين حمامات = bathrooms 2; السعر مئة ألف ريال with rent = monthly_rent 100000 and currency YER. '
            .'مقدم ثلاثة أشهر = rental_conditions advance months 3; ضمانة تجارية = guarantor. Do not turn advance rent into the monthly amount. '
            .'String fields contain text, numeric fields actual JSON numbers, boolean fields actual JSON booleans. Omit only unmentioned or unclear facts. '
            .'Field reference: '.json_encode($properties, JSON_THROW_ON_ERROR).'.',
            ['message' => $providerMessage, 'current_facts' => (object) $this->providerText($current),
                ...(config('gemini.efficient_prompts') ? [] : ['property_schema' => app(DynamicPropertySchema::class)->definition()])], $schema,
        );
        try {
            $proposed = $this->modelFields($result, $properties);
            $explicit = app(ExplicitListingFacts::class);
            $literal ??= $explicit->extract($message, $current['currency'] ?? 'YER');
            $money = array_intersect_key($literal, array_flip(['purpose', 'price', 'monthly_rent', 'currency',
                'sai_amount_type', 'fixed_sai_amount', 'broker_sai_rate_percent']));
            if ($version === 2) {
                // Free-text suggestions can only populate money explicitly parsed from this brief.
                $proposed = array_diff_key($proposed, array_flip(['price','monthly_rent','currency','sai_amount_type','fixed_sai_amount','broker_sai_rate_percent']));
            }
            $fields = $this->facts($this->reviewableSai(array_replace($proposed, $money), $current, $version));
            // A unit identifier affects property identity. Accept it only from
            // a distinct explicit unit label, never a model's floor inference.
            unset($fields['unit_number']);
            if ($explicit->hasMixedCurrencies($message, $current['currency'] ?? 'YER') || (($fields['currency'] ?? null) === 'YER_NEW'
                && ($version < 2 || ($fields['purpose'] ?? $current['purpose'] ?? null) !== 'sale'))) {
                unset($fields['price'], $fields['monthly_rent'], $fields['currency'], $fields['fixed_sai_amount']);
                if (($fields['sai_amount_type'] ?? null) === 'fixed') unset($fields['sai_amount_type']);
            }
            $unit = $explicit->unitNumber($message);
            if ($unit !== null) $fields['unit_number'] = $unit;
            if (isset($fields['floor_number'])) $fields['floor_number']=app(DynamicPropertySchema::class)->normalizeFloor($fields['floor_number']);
            $effective=array_merge($current,$fields);
            $effective=app(DynamicPropertySchema::class)->validateApartmentFloor($effective,'facts.floor_number');
            $fields=array_intersect_key(app(DynamicPropertySchema::class)->facts($effective),$fields);
        } catch (ValidationException) {
            $this->gemini->unavailable();
        }
        return ['fields' => (object) $fields, 'requires_review' => true,
            'message' => 'راجع المواصفات المقترحة قبل استخدامها. لم نحفظ أو ننشر أي إعلان.'];
    }

    private function modelFields(array $result, array $definitions): array
    {
        if (array_keys($result) !== ['fields'] || ! $result['fields'] instanceof \stdClass) $this->gemini->unavailable();
        $fields = get_object_vars($result['fields']);
        foreach ($fields as $key => $value) {
            $valid = match ($definitions[$key]['type'] ?? null) {
                'string' => is_string($value) && trim($value) !== '',
                'number' => is_int($value) || (is_float($value) && is_finite($value)),
                'integer' => is_int($value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                default => false,
            };
            if (! $valid) $this->gemini->unavailable();
        }
        if (isset($fields['rental_conditions'])) {
            $fields['rental_conditions'] = array_map(function ($condition): array {
                if (! $condition instanceof \stdClass || ! is_string($condition->kind ?? null)
                    || (property_exists($condition, 'months') && ! is_int($condition->months))
                    || (property_exists($condition, 'text') && ! is_string($condition->text))) {
                    $this->gemini->unavailable();
                }
                return get_object_vars($condition);
            }, $fields['rental_conditions']);
            app(RentalConditionService::class)->normalize($fields['rental_conditions']);
        }
        if (isset($fields['units_per_floor'])
            && array_filter($fields['units_per_floor'], is_int(...)) !== $fields['units_per_floor']) $this->gemini->unavailable();

        return Validator::make($fields, $this->rules())->validate();
    }

    private function providerText(array $values): array
    {
        return array_map(fn ($value) => match (true) {
            is_array($value) => $this->providerText($value),
            is_string($value) => AiInputPrivacy::publicText($value, 5000),
            default => $value,
        }, $values);
    }

    public function description(array $facts, string $sourceDescription = ''): array
    {
        if (trim($sourceDescription) !== '') return $this->improveDescription($sourceDescription);
        // This free-description field focuses on useful property features. The
        // complete ad composer still retains its separate price/terms sections.
        $facts = array_diff_key($facts, array_flip(['price','monthly_rent','currency','rental_conditions',
            'sai_amount_type','broker_sai_rate_percent','fixed_sai_amount']));
        $sentences = $this->sentences($facts);
        if ($sentences === []) throw ValidationException::withMessages(['facts' => ['أدخل مواصفات العقار أولًا.']]);
        // Gemini chooses a readable order; every rendered sentence is bound to
        // a verified input fact. Free generated claims never enter the result.
        $result = $this->gemini->forTask('listing_description', fn () => $this->gemini->object(
            'Arrange the supplied Arabic property facts into a professional, clear listing description. '
            .'Return fact_order with each useful fact key once, beginning with title/type/purpose/address as available. '
            .'The server writes one natural Arabic paragraph of up to four connected sentences, never field labels or repeated type/purpose. '
            .'Do not produce new text, specifications, assurances or investment promises. Select direct or invitation for the introductory tone.',
            ['verified_facts' => $this->providerText($sentences)], ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'fact_order' => ['type' => 'array', 'items' => ['type' => 'string']],
                'tone' => ['type' => 'string', 'enum' => ['direct', 'invitation']],
            ], 'required' => ['fact_order', 'tone']],
        ));
        try {
            Validator::make($result, ['fact_order' => ['required', 'array', 'list', 'min:1', 'max:'.count($sentences)],
                'fact_order.*' => ['bail', 'required', 'string', Rule::in(array_keys($sentences)), 'distinct'],
                'tone' => ['bail', 'required', 'string', Rule::in(['direct', 'invitation'])]])->validate();
            if (array_diff(array_keys($result), ['fact_order', 'tone']) !== []) $this->gemini->unavailable();
        } catch (ValidationException) { $this->gemini->unavailable(); }
        return app(ListingDescriptionComposer::class)->compose($facts, $result['tone'] === 'invitation');
    }

    private function improveDescription(string $source): array
    {
        if (AiInputPrivacy::containsSecrets($source)) $this->gemini->unavailable();
        $parts = preg_split('/(?:[\r\n]+|(?<=[.!؟؛،])\s+)/u', trim($source));
        $details = []; $seen = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/\s+/u', ' ', $part));
            $part = preg_replace('/^[.،؛!؟]+|[.،؛!؟]+$/u', '', $part);
            if ($part === '' || isset($seen[$part])) continue;
            $seen[$part] = true; $details[] = $part;
        }
        if ($details === []) throw ValidationException::withMessages(['description'=>['اكتب التفاصيل الحقيقية التي تريد تحسينها.']]);
        $result = $this->gemini->forTask('listing_description', fn () => $this->gemini->object(
            'Order these user-written Arabic property details into a natural, attractive paragraph. '
            .'Return EVERY detail index exactly once, leading with the most useful actual feature. '
            .'The server preserves the literal details and removes exact repetition. Do not invent or rewrite text, facts, amenities or assurances.',
            ['user_details'=>$this->providerText($details)], ['type'=>'object','additionalProperties'=>false,'properties'=>[
                'detail_order'=>['type'=>'array','items'=>['type'=>'integer']]], 'required'=>['detail_order']]));
        $order = $result['detail_order'] ?? null;
        if (array_keys($result) !== ['detail_order'] || !is_array($order) || !array_is_list($order)) $this->gemini->unavailable();
        $sorted = $order; sort($sorted);
        if ($sorted !== range(0, count($details)-1)) $this->gemini->unavailable();
        $text = implode('. ', array_map(fn ($index) => $details[$index], $order)).'.';
        if (mb_strlen($text) > 5000) $this->gemini->unavailable();
        return ['description'=>$text, 'fact_keys'=>['user_description'], 'requires_review'=>true];
    }

    public function question(Property $property, string $question): array
    {
        $facts = array_intersect_key($property->toArray(), array_flip(array_keys($this->rules())));
        $facts['area_value'] = $property->area_value ?? $property->area_m2;
        $facts['area_unit'] = $property->area_unit ?? 'sqm';
        if ($property->type === 'floor') { $facts['type'] = 'apartment'; $facts['unit_occupies_entire_floor'] = true; }
        $sentences = $this->sentences($facts);
        $description = AiInputPrivacy::publicText((string) $property->description, 5000);
        $question = AiInputPrivacy::publicText($question, 800);
        if ($question === '') $this->gemini->unavailable();
        $result = $this->gemini->forTask('property_question', fn () => $this->gemini->object(
            'Select the supplied property fact keys that answer the Arabic question. Never answer from world knowledge. '
            .'If a needed fact is absent, return no keys. Optionally extract an EXACT, contiguous quote from listing_description (up to 400 characters) only when it directly answers the question. '
            .'Do not make guesses, calculate fees or payments, give legal advice or claim anything absent from the listing. '
            .'Return keys and quote only. The server will compose the answer from original data.',
            ['question' => $question, 'available_facts' => $this->providerText($sentences), 'listing_description' => $description],
            ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'keys' => ['type' => 'array', 'items' => ['type' => 'string']],
                'quote' => ['type' => 'string'],
            ], 'required' => ['keys', 'quote']],
        ));
        try {
            Validator::make($result, ['keys' => ['present', 'array', 'list', 'max:5'],
                'keys.*' => ['bail', 'required', 'string', Rule::in(array_keys(self::LABELS)), 'distinct'],
                'quote' => ['present', 'string', 'max:400']])->validate();
            if (array_diff(array_keys($result), ['keys', 'quote']) !== []) $this->gemini->unavailable();
        } catch (ValidationException) { $this->gemini->unavailable(); }
        $answer = [];
        foreach ($result['keys'] as $key) if (isset($sentences[$key])) $answer[] = $sentences[$key];
        $quote = trim($result['quote']);
        if ($quote !== '' && mb_strpos($description, $quote) !== false) $answer[] = $quote;
        return ['answer' => $answer ? implode('، ', $answer) : 'هذه المعلومة غير مذكورة في الإعلان. يمكنك سؤال المعلن من المحادثة.',
            'source' => 'listing', 'property_id' => $property->id, 'not_mentioned' => $answer === []];
    }

    /** Copy is composed on the server from the facts the advertiser selected. */
    public function draftCopy(array $facts, int $version = 1): array
    {
        $facts = $this->facts($this->reviewableSai($facts, [], $version));
        $type = $facts['type'] ?? null;
        $purpose = $facts['purpose'] ?? null;
        $facts=app(DynamicPropertySchema::class)->facts($facts);
        $title = trim((string) ($facts['title'] ?? ''));
        if ($title === '') {
            $title = self::TYPES[$type] ?? 'عقار';
            if (in_array($purpose, ['sale', 'rent'], true)) $title .= $purpose === 'rent' ? ' للإيجار' : ' للبيع';
            $place = trim((string) ($facts['district'] ?? $facts['governorate'] ?? $facts['address'] ?? ''));
            if ($place !== '') $title .= ' في '.$place;
            $title = mb_substr($title, 0, 160);
        }
        return ['title' => $title] + app(ListingDescriptionComposer::class)->compose($facts);
    }

    private function sentences(array $facts): array
    {
        $facts=app(DynamicPropertySchema::class)->facts($facts);
        $result = [];
        foreach (['title', 'address'] as $key) if (is_string($facts[$key] ?? null) && trim($facts[$key]) !== '') $result[$key] = trim($facts[$key]);
        if (isset(self::TYPES[$facts['type'] ?? ''])) $result['type'] = self::TYPES[$facts['type']];
        if (isset($facts['purpose']) && in_array($facts['purpose'], ['sale', 'rent'], true)) $result['purpose'] = $facts['purpose'] === 'sale' ? 'معروض للبيع' : 'معروض للإيجار';
        $currency = $facts['currency'] ?? 'YER';
        foreach (['price', 'monthly_rent', 'area_value', 'bedrooms', 'bathrooms', 'floors_count', 'shop_openings'] as $key) {
            if (! isset($facts[$key]) || ! is_numeric($facts[$key]) || $facts[$key] <= 0) continue;
            if ($key === 'price' && ($facts['purpose'] ?? '') === 'rent') continue;
            if ($key === 'monthly_rent' && ($facts['purpose'] ?? '') !== 'rent') continue;
            $suffix = match ($key) { 'price', 'monthly_rent' => ' '.$currency,
                'area_value' => ' '.(self::UNITS[$facts['area_unit'] ?? 'sqm'] ?? 'م²'), default => '' };
            $result[$key] = self::LABELS[$key].': '.rtrim(rtrim(number_format((float) $facts[$key], 2, '.', ''), '0'), '.').$suffix;
        }
        if (($facts['units_per_floor'] ?? [])!==[]) $result['units_per_floor']='الوحدات حسب ترتيب الأدوار: '.implode('، ',$facts['units_per_floor']);
        if (is_string($facts['floor_number'] ?? null) && trim($facts['floor_number']) !== '') $result['floor_number'] = 'الدور: '.$facts['floor_number'];
        foreach (['has_parking'] as $key) if (isset($facts[$key])) $result[$key] = ((bool) $facts[$key] ? 'يوجد ' : 'لا يوجد ').self::LABELS[$key];
        if (isset(self::FACADES[$facts['building_facade'] ?? ''])) $result['building_facade'] = 'واجهة '.self::FACADES[$facts['building_facade']];
        if (($facts['unit_occupies_entire_floor'] ?? false) === true) $result['unit_occupies_entire_floor'] = 'الوحدة تشغل الدور كاملًا';
        return $result;
    }
}
