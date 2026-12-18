<?php

namespace App\Services;

use App\Models\Governorate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SmartSearchService
{
    public const TYPES = ['apartment', 'house', 'villa', 'building', 'land', 'farm', 'shop', 'office'];
    public const FIELDS = ['type', 'types', 'purpose', 'search', 'currency', 'min_price', 'max_price', 'min_area_m2', 'max_area_m2',
        'min_bedrooms', 'min_bathrooms', 'floor_number', 'has_parking', 'building_facade', 'unit_occupies_entire_floor',
        'min_parking_spaces', 'has_separate_majlis', 'has_majlis_bathroom', 'land_use', 'min_street_width', 'has_yard',
        'min_office_rooms', 'farm_water_source', 'farm_crop_type', 'has_section_elevator', 'min_floors', 'min_total_units', 'min_shop_openings'];

    // Old clients may still send this retired field. Preserve the existing
    // schema behavior (discard it), without teaching the model to emit it or
    // reinterpreting it as the distinct, current section-elevator criterion.
    private const LEGACY_INPUT_FIELDS = ['has_elevator'];

    public const CONTEXT_FIELDS = ['governorate_code', 'governorate', 'advertiser_id', 'spotlight', 'area_polygon', 'latitude', 'longitude', 'radius_km', 'south', 'west', 'north', 'east'];

    private const PROVIDER_PATCH_SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'properties' => [
            'set' => ['type' => 'object', 'additionalProperties' => true],
            'remove' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['set', 'remove'],
    ];

    public function __construct(private readonly GeminiClient $gemini) {}

    public function validate(array $filters): array
    {
        $filters = SanaaRegion::fields($filters);
        if (array_diff(array_keys($filters), array_merge(self::FIELDS, self::CONTEXT_FIELDS, self::LEGACY_INPUT_FIELDS)) !== []) {
            throw ValidationException::withMessages(['filters' => ['يوجد فلتر غير مدعوم.']]);
        }
        $rules = ['type' => ['nullable', Rule::in(self::TYPES)], 'purpose' => ['nullable', Rule::in(['sale', 'rent'])],
            'types' => ['nullable', 'array', 'list', 'max:8'], 'types.*' => ['required', 'string', 'distinct', Rule::in(self::TYPES)],
            'search' => ['nullable', 'string', 'max:120'], 'currency' => ['nullable', Rule::in(PropertySaiService::SALE_CURRENCIES)],
            'floor_number' => ['nullable', 'string', 'max:32'],
            'building_facade' => ['nullable', Rule::in(['north', 'south', 'east', 'west', 'northeast', 'northwest', 'southeast', 'southwest', 'multiple'])]];
        foreach (['min_price', 'max_price', 'min_area_m2', 'max_area_m2'] as $key) $rules[$key] = ['nullable', 'numeric', 'between:0,1000000000000'];
        foreach (['min_bedrooms', 'min_bathrooms'] as $key) $rules[$key] = ['nullable', 'integer', 'between:0,50'];
        foreach (['has_parking', 'has_elevator', 'unit_occupies_entire_floor'] as $key) $rules[$key] = ['nullable', 'boolean'];
        $rules += CategoryListingFeatures::filterRules();
        foreach (self::CONTEXT_FIELDS as $key) $rules[$key] = app(PropertyDiscoveryFilterService::class)->rules()[$key];
        $value = Validator::make($filters, $rules)->validate();
        app(PropertyDiscoveryFilterService::class)->validateGeometry($value);
        $value = array_filter($value, fn ($v) => $v !== null && $v !== '');
        if (isset($value['search'])) {
            $value['search'] = $this->activeCityName($value['search']) ?? $value['search'];
        }
        foreach (['min_price' => 'max_price', 'min_area_m2' => 'max_area_m2'] as $min => $max) {
            if (isset($value[$min], $value[$max]) && $value[$min] > $value[$max]) {
                throw ValidationException::withMessages(['filters' => ['الحد الأدنى يجب ألا يتجاوز الحد الأعلى.']]);
            }
        }
        foreach ($rules as $key => $constraints) {
            if (! in_array($key, self::CONTEXT_FIELDS, true) && in_array('boolean', $constraints, true) && isset($value[$key])) {
                $value[$key] = (bool) $value[$key];
            }
        }
        $value=app(DynamicPropertySchema::class)->filters($value);
        return $value;
    }

    private function activeCityName(string $keyword): ?string
    {
        $key = function (string $name): string {
            $name = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $name);
            $name = strtr($name, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);
            return preg_replace('/^[\s.,،؛:]+|[\s.,،؛:]+$/u', '', preg_replace('/\s+/u', ' ', $name));
        };
        $candidate = preg_replace('/^(?:مدينه|محافظه)\s*/u', '', $key($keyword));
        $candidate = match ($candidate) {
            'ذماء' => 'ذمار', 'صنعا' => 'صنعاء', 'سقطري' => 'ارخبيل سقطري',
            default => $candidate,
        };
        foreach (Governorate::query()->where('is_active', true)->pluck('name_ar') as $city) {
            if ($candidate === $key($city)) return $city;
        }
        return null;
    }

    private function explicitSearchPatch(string $message): ?array
    {
        $normalize = app(PropertyDiscoveryFilterService::class)->normalizeArabicSearch(...);
        $text = $normalize($message);
        // Match the complete request so extra filters, alternatives and unknown places
        // continue through the existing interpretation path.
        if (preg_match('/\A(?:(?:ابحث (?:لي )?عن|اريد|ابغي|اشتي|ادور علي) )?(\p{Arabic}+) (للبيع|للايجار)(?: (?:في|داخل) (.{1,120}))?\z/u', $text, $parts) !== 1) {
            return null;
        }

        [, $spokenType, $purpose] = $parts;
        $typeLabels = app(DynamicPropertySchema::class)->definition()['types'];
        $type = match ($spokenType) {
            'بيت' => 'house',
            'دكان' => config('gemini.efficient_prompts') ? 'shop' : false,
            default => array_search($spokenType, array_map($normalize, $typeLabels), true),
        };
        if (! in_array($type, self::TYPES, true) && ! in_array($spokenType, ['عقار', 'عقارات'], true)) {
            return null;
        }

        $set = ['purpose' => $purpose === 'للبيع' ? 'sale' : 'rent'];
        if ($type !== false) {
            $set['type'] = $type;
        }
        if (isset($parts[3])) {
            $city = $this->activeCityName($parts[3]);
            if ($city === null) {
                $location = preg_split('/\s+(?=(?:فيها|فيه|مع|وبحد|بحد|حد|الحد|اقل|اكثر)\s)/u', $parts[3], 2);
                if (! isset($location[1])) {
                    return null;
                }
                $city = $this->activeCityName($location[0]);
                $details = app(ExplicitSearchAmendments::class)->completeDetails($location[1]);
                if ($city === null || $details === null) {
                    return null;
                }
                $set += $details;
            }
            $set['search'] = $city;
        }

        return ['set' => $set, 'remove' => []];
    }

    public function update(string $message, array $current): array
    {
        $current = $this->validate($current);
        if (AiInputPrivacy::containsSecrets($message)) {
            throw ValidationException::withMessages(['message' => ['اكتب مواصفات البحث واحذف رموز الدخول والبيانات الخاصة.']]);
        }
        $efficient = (bool) config('gemini.efficient_prompts');
        $filterDefinitions = $this->modelFilterDefinitions();
        $explicit = $this->explicitSearchPatch($message);
        if ($explicit === null && $efficient) {
            $details = app(ExplicitSearchAmendments::class)->completeDetails($message);
            if ($details !== null) $explicit = ['set' => $details, 'remove' => []];
        }

        $providerContext = array_intersect_key($current, array_flip(self::FIELDS));
        // Validate only the new turn with the provider. Coordinates, sponsor ID
        // and exact boundaries are inherited locally and never needed to parse it.
        if (isset($providerContext['search'])) {
            $providerContext['search'] = AiInputPrivacy::publicText($providerContext['search'], 120);
        }
        $providerMessage = AiInputPrivacy::publicText($message, 5000);
        if ($explicit === null && $providerMessage === '') $this->gemini->unavailable();
        try {
            $patch = $explicit ?? $this->gemini->forTask('search', fn () => $this->gemini->object(
                'Interpret an Arabic Yemen real-estate search follow-up as a PATCH to current_filters. Return only set and remove. '
                .'Set ONLY explicitly requested changes and remove ONLY explicitly withdrawn criteria. Preserve every unmentioned filter. '
                .'Changing type does not reset location, budget or purpose. Extract every explicitly stated criterion in the follow_up, including للبيع=sale and للإيجار=rent. '
                .'Use the types array for every requested type selection, including one item for a single type. '
                .'To remove only one selected type, set types to the remaining selection; remove type or types only when withdrawing the entire type constraint. '
                .'Examples: current_filters={"search":"إب","min_price":100000000}, follow_up="خلها أرض للبيع" => {"set":{"types":["land"],"purpose":"sale"},"remove":[]}. '
                .'current_filters={"type":"land","purpose":"sale","search":"إب","min_price":100000000}, follow_up="في ذمار بدل إب" => {"set":{"search":"ذمار"},"remove":[]}. '
                .'current_filters={"search":"إب","min_price":100000000}, follow_up="ألغ الحد الأدنى للسعر" => {"set":{},"remove":["min_price"]}. '
                .'Map coordinates, polygon, bounds, governorate, advertiser_id and spotlight in current_filters are read-only source constraints chosen by the user; never change or remove them. The user may remove their chips manually. '
                .'Resolve references against current_filters. Use search for the explicitly requested place. '
                .'Example: "شقة للإيجار في ذمار" => {"set":{"types":["apartment"],"purpose":"rent","search":"ذمار"},"remove":[]}. '
                .'Prices mean MONTHLY rent when the effective purpose is rent; they never mean advance payment or commission. '
                .'Numbers such as 50 ألف mean 50000. Rooms map to min_bedrooms. A whole floor sets types to ["apartment"] and unit_occupies_entire_floor to true. '
                .'Elevator availability uses has_section_elevator: true for present, false for explicitly absent. Never emit the retired has_elevator field. '
                .'Never invent unavailable fields, listings, results or locations. If the request is unclear or outside property search, return empty set and remove. '
                .'A reset is handled by the app button, not by dropping all filters. Use remove to clear a filter. '
                .'Use the filter reference for set. Limit search to 120 characters and floor_number to 32. '
                .'Filter reference: '.json_encode($filterDefinitions, JSON_THROW_ON_ERROR).'.',
                ['current_filters' => $providerContext, 'follow_up' => $providerMessage,
                    ...($efficient ? [] : ['property_schema' => app(DynamicPropertySchema::class)->definition()])], self::PROVIDER_PATCH_SCHEMA,
                preserveNestedObjects: true,
            ));
        } catch (HttpResponseException $error) {
            if ($error->getResponse()->getStatusCode() === 503) {
                Log::notice('Smart search model unavailable', ['reason' => $this->gemini->probeFailure()]
                    + $this->gemini->probeFailureContext());
            }
            throw $error;
        }

        try {
            if (array_diff(array_keys($patch), ['set', 'remove']) !== []) {
                throw ValidationException::withMessages(['patch' => ['Unsupported patch members.']]);
            }
            if ($explicit === null) {
                // JSON objects and lists must be distinct, even when empty.
                if (! (($patch['set'] ?? null) instanceof \stdClass)) {
                    throw ValidationException::withMessages(['set' => ['Expected a JSON object.']]);
                }
                $patch['set'] = get_object_vars($patch['set']);
            }
            Validator::make($patch, ['set' => ['present', 'array:'.implode(',', self::FIELDS)],
                'remove' => ['bail', 'present', 'array', 'list', 'max:'.count(self::FIELDS)],
                'remove.*' => ['bail', 'required', 'string', Rule::in(self::FIELDS)]])->validate();
            if ($explicit === null) $this->validateModelValues($patch['set'], $filterDefinitions);
            $next = $current;
            if (isset($patch['set']['type'], $patch['set']['types'])) {
                if ($patch['set']['types'] !== [$patch['set']['type']]) {
                    throw ValidationException::withMessages(['types' => ['Conflicting type selections.']]);
                }
                unset($patch['set']['types']);
            }
            // Reject malformed model values before reconciling explicit facts.
            // A successful but sparse/wrong patch must not reverse a clear
            // price ceiling or narrow an unmentioned multi-type selection.
            $this->validate($patch['set']);
            $amendments = app(ExplicitSearchAmendments::class);
            if ($efficient && $explicit === null) $patch = $amendments->ground($message, $patch, $current['currency'] ?? null);
            $patch = $amendments->reconcile($message, $patch);
            foreach ($patch['remove'] as $key) {
                if (in_array($key, ['type', 'types'], true)) unset($next['type'], $next['types']);
                else unset($next[$key]);
            }
            foreach ($patch['set'] as $key => $value) {
                if ($key === 'type') unset($next['types']);
                if ($key === 'types') unset($next['type']);
                if ($value === null) unset($next[$key]); else $next[$key] = $value;
            }
            // A type amendment can omit a plainly spoken sale/rent purpose.
            // Complete only that closed enum; ambiguous/negative text stays AI-led.
            if ((isset($patch['set']['type']) || isset($patch['set']['types'])) && ($purpose = $this->literalPurpose($message)) !== null) {
                $next['purpose'] = $purpose;
            }
            $next = $this->validate($next);
        } catch (ValidationException) {
            Log::notice('Smart search patch failed validation');
            $this->gemini->unavailable();
        }
        return ['filters' => $next, 'suggestions' => $this->suggestions($next),
            'changed' => $current !== $next, 'message' => $current === $next ? 'لم نغيّر شروطك. يمكنك توضيح الطلب أو تعديل الشرائح.' : 'حدّثنا شروط البحث مع الاحتفاظ ببقية اختياراتك.'];
    }

    private function literalPurpose(string $message): ?string
    {
        $text = strtr(preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', $message),
            ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا']);
        if (preg_match('/(?<!\p{L})(?:لا|ليس|ليست|لست|لن|ما|مو|مش|بدون|غير|الا|الغ|الغي|الغاء|ازل|ازالة|احذف|حذف|شيل|استبعد|استبعاد|هل|ليش|لماذا|كيف|تقصد|not|no|without|exclude|remove|why|whether)(?!\p{L})/iu', $text)) return null;
        $sale = preg_match('/(?<!\p{L})للبيع(?!\p{L})/u', $text) === 1;
        $rent = preg_match('/(?<!\p{L})للايجار(?!\p{L})/u', $text) === 1;
        return $sale === $rent ? null : ($sale ? 'sale' : 'rent');
    }

    public function suggestions(array $filters): array
    {
        $type = $filters['type'] ?? null;
        $keys = match ($type) {
            'apartment' => ['min_bedrooms', 'floor_number', 'has_parking'],
            'house', 'villa' => ['min_bedrooms', 'min_area_m2', 'has_parking'],
            'land' => ['min_area_m2', 'building_facade', 'max_area_m2', 'search'],
            'farm' => ['min_area_m2', 'max_area_m2', 'search'],
            'shop', 'office' => ['min_area_m2', 'floor_number', 'building_facade'],
            default => array_merge(empty($filters['types']) ? ['type'] : [], ['purpose', 'search', 'max_price']),
        };
        $allowed=app(DynamicPropertySchema::class)->filters($filters+array_fill_keys($keys,true));
        return array_values(array_filter($keys,fn($key)=>!array_key_exists($key,$filters) && array_key_exists($key,$allowed)));
    }

    private function validateModelValues(array $values, array $filterDefinitions): void
    {
        foreach ($values as $key => $value) {
            // Accept the existing legacy key while guiding Gemini to use types.
            $type = $key === 'type' ? 'string' : ($filterDefinitions[$key]['type'] ?? null);
            $valid = match ($type) {
                'string' => is_string($value) && trim($value) !== '',
                'number' => is_int($value) || (is_float($value) && is_finite($value)),
                'integer' => is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value) && array_filter($value, is_string(...)) === $value,
                default => false,
            };
            if (! $valid) {
                throw ValidationException::withMessages(['set.'.$key => ['Invalid search filter value.']]);
            }
        }
    }

    private function modelFilterDefinitions(): array
    {
        // These hints go in the instruction. The provider compiles only the patch envelope.
        $result = ['types' => ['type' => 'array', 'maxItems' => count(self::TYPES), 'items' => ['type' => 'string', 'enum' => self::TYPES]],
            'purpose' => ['type' => 'string', 'enum' => ['sale', 'rent']],
            'search' => ['type' => 'string'],
            'currency' => ['type' => 'string', 'enum' => PropertySaiService::SALE_CURRENCIES],
            'floor_number' => ['type' => 'string'],
            'building_facade' => ['type' => 'string', 'enum' => ['north', 'south', 'east', 'west', 'northeast', 'northwest', 'southeast', 'southwest', 'multiple']]];
        foreach (['min_price', 'max_price', 'min_area_m2', 'max_area_m2'] as $key) $result[$key] = ['type' => 'number', 'minimum' => 0, 'maximum' => 1000000000000];
        foreach (['min_bedrooms', 'min_bathrooms'] as $key) $result[$key] = ['type' => 'integer', 'minimum' => 0, 'maximum' => 50];
        foreach (['has_parking', 'unit_occupies_entire_floor'] as $key) $result[$key] = ['type' => 'boolean'];
        return $result + CategoryListingFeatures::filterModelProperties();
    }
}
