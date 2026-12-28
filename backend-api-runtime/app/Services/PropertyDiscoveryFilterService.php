<?php

namespace App\Services;

use App\Models\Property;
use App\Models\SupportModerationAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** One public filtering contract for discovery, saved results and match alerts. */
class PropertyDiscoveryFilterService
{
    private const TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'land', 'shop', 'office', 'farm'];
    private const PURPOSES = ['sale', 'rent'];
    private const FACADES = ['north', 'south', 'east', 'west', 'northeast', 'northwest', 'southeast', 'southwest', 'multiple'];

    public function __construct(private readonly PropertyIdentityService $identity) {}

    public function publicQuery(): Builder
    {
        return Property::query()
            ->with('latestPriceEvent')
            ->publiclyVisible();
    }

    public static function nearbyVisibilityGeneration(): string
    {
        $revision = (int) DB::table('market_inventory_state')->where('id', 1)->value('revision');
        $elapsed = SupportModerationAction::query()->where('expires_at', '<=', now())->count();

        return (string) ($revision + $elapsed);
    }

    public static function refreshNearbyVisibilityAfterCommit(): void
    {
        DB::table('market_inventory_state')->where('id', 1)->increment('revision');
        DB::afterCommit(static function (): void {
            try {
                Cache::forget(\App\Http\Controllers\Api\GeneralManagerDashboardController::CACHE_KEY);
                Cache::forget('general-manager:insights:v2');
            } catch (\Throwable $error) {
                report($error);
            }
        });
    }

    public function rules(): array
    {
        return [
            'area_polygon' => ['nullable', 'string', 'max:8192'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'between:0.1,100'],
            'south' => ['nullable', 'numeric', 'between:-90,90'],
            'west' => ['nullable', 'numeric', 'between:-180,180'],
            'north' => ['nullable', 'numeric', 'between:-90,90'],
            'east' => ['nullable', 'numeric', 'between:-180,180'],
            'advertiser_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'currency' => ['nullable', 'string', 'regex:/^(?:[A-Za-z]{3}|YER_NEW)$/D'],
            'max_monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'min_monthly_rent' => ['nullable', 'numeric', 'min:0'],
            'governorate' => ['nullable', 'string', 'max:120'],
            'governorate_code' => ['nullable', Rule::in(app(YemenGovernorateCatalog::class)->codes()), Rule::exists('governorates', 'code')->where('is_active', true)],
            'floor_number' => ['nullable', 'string', 'max:32'],
            'building_facade' => ['nullable', Rule::in(self::FACADES)],
            'has_parking' => ['nullable', 'boolean'], 'has_elevator' => ['nullable', 'boolean'],
            'unit_occupies_entire_floor' => ['nullable', 'boolean'],
            'spotlight' => ['nullable', 'boolean'],
            'purpose' => ['nullable', Rule::in(self::PURPOSES)],
            'type' => ['nullable', Rule::in(self::TYPES)],
            'types' => ['nullable', 'array', 'list', 'max:8'],
            'types.*' => ['required', 'string', 'distinct', Rule::in(array_values(array_diff(self::TYPES, ['floor'])))],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'min_bedrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_bathrooms' => ['nullable', 'integer', 'min:0', 'max:50'],
            'min_area_m2' => ['nullable', 'numeric', 'min:0'],
            'max_area_m2' => ['nullable', 'numeric', 'min:0'],
        ] + CategoryListingFeatures::filterRules();
    }

    public function apply(Builder $query, array $validated): void
    {
        $validated=app(DynamicPropertySchema::class)->filters($validated);
        if (isset($validated['advertiser_id'])) $query->where('user_id', $validated['advertiser_id']);
        $governorate = $validated['governorate'] ?? '';
        $governorateCode = $validated['governorate_code'] ?? '';
        $sanaaLocationTerm = $this->isSanaaLocationTerm($validated);
        if ($governorateCode === '' && ($sanaaLocationTerm || SanaaRegion::matchesGovernorateName($governorate))) {
            $governorateCode = SanaaRegion::CODE;
        }
        if ($governorateCode !== '') {
            // Picker, GPS and historical city codes share the current market boundary.
            app(YemenGovernorateCatalog::class)->apply($query, $governorateCode);
        } elseif ($governorate !== '') {
            $aliases = $this->governorateAliases($governorate);
            $query->where(function (Builder $regional) use ($aliases): void {
                $regional->whereHas('geoCell.governorate', fn ($g) => $g->where('is_active', true)->whereIn('name_ar', $aliases))
                    ->orWhere(function (Builder $legacy) use ($aliases): void {
                        $legacy->whereNull('geo_cell_id')->where(function (Builder $address) use ($aliases): void {
                            foreach ($aliases as $name) $address->orWhere('address', DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like', '%'.$name.'%');
                        });
                    });
            });
        }
        if (($validated['spotlight'] ?? false)) $query->where('spotlight_until', '>', now());
        foreach (['has_parking', 'has_elevator', 'building_facade'] as $field) if (isset($validated[$field])) $query->where($field, $validated[$field]);
        if (isset($validated['floor_number'])) {
            $floor = $this->identity->normalizeFloorForSearch($validated['floor_number']);
            $query->where(fn (Builder $q) => $q->where('floor_number', $validated['floor_number'])
                ->orWhereHas('propertyAsset', fn ($asset) => $asset->where('floor_number', $floor)));
        }
        if (array_key_exists('unit_occupies_entire_floor', $validated) && $validated['unit_occupies_entire_floor'] !== null) {
            if ((bool) $validated['unit_occupies_entire_floor']) $query->where(fn ($q) => $q->where('type', 'floor')->orWhere('unit_occupies_entire_floor', true));
            else $query->where('type', '<>', 'floor')->where('unit_occupies_entire_floor', false);
        }
        if (isset($validated['currency'])) $query->where('currency', strtoupper($validated['currency']));
        if (isset($validated['max_monthly_rent'])) {
            $query->where('purpose', 'rent')->where('monthly_rent', '<=', $validated['max_monthly_rent']);
        }
        if (isset($validated['min_monthly_rent'])) $query->where('purpose', 'rent')->where('monthly_rent', '>=', $validated['min_monthly_rent']);
        $search = $sanaaLocationTerm ? '' : $this->normalizeArabicSearch((string) ($validated['search'] ?? ''));
        if ($search !== '') {
            $tokens = preg_split('/\\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($tokens as $token) {
                $query->where(function (Builder $tokenQuery) use ($token): void {
                    foreach (['title', 'description', 'address'] as $field) {
                        $tokenQuery->orWhereRaw(
                            $this->normalizedArabicSql($field).' LIKE ?',
                            ['%'.$token.'%'],
                        );
                    }
                });
            }
        }

        if (!empty($validated['types'])) {
            $types = $validated['types'];
            if (in_array('apartment', $types, true)) $types[] = 'floor';
            $query->whereIn('type', array_values(array_unique($types)));
        } elseif (($validated['type'] ?? null) === 'apartment') {
            $query->whereIn('type', ['apartment', 'floor']);
        } elseif (($validated['type'] ?? null) === 'floor') {
            $query->where(fn (Builder $scope) => $scope->where('type', 'floor')
                ->orWhere(fn (Builder $unit) => $unit->where('type', 'apartment')->where('unit_occupies_entire_floor', true)));
        } elseif (! empty($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        foreach (['purpose'] as $field) {
            if (! empty($validated[$field])) {
                $query->where($field, $validated[$field]);
            }
        }

        $bounds = [
            'min_price' => ['price', '>='],
            'max_price' => ['price', '<='],
            'min_bedrooms' => ['bedrooms', '>='],
            'min_bathrooms' => ['bathrooms', '>='],
            'min_area_m2' => ['area_m2', '>='],
            'max_area_m2' => ['area_m2', '<='],
        ];

        foreach ($bounds as $input => [$column, $operator]) {
            if (isset($validated[$input])) {
                $query->where($column, $operator, $validated[$input]);
            }
        }
        app(CategoryListingFeatures::class)->apply($query, $validated);
    }

    public function applySearchOrdering(Builder $query, array $validated, string $sort): void
    {
        if ($sort !== 'latest' || $this->isSanaaLocationTerm($validated)) return;
        $search = $this->normalizeArabicSearch((string) ($validated['search'] ?? ''));
        if ($search === '') return;

        $title = $this->normalizedArabicSql('title');
        $address = $this->normalizedArabicSql('address');
        $prefix = $search.'%';

        $query->orderByRaw(
            "CASE
                WHEN {$title} = ? THEN 0
                WHEN {$address} = ? THEN 1
                WHEN {$title} LIKE ? THEN 2
                WHEN {$address} LIKE ? THEN 3
                WHEN {$title} LIKE ? THEN 4
                WHEN {$address} LIKE ? THEN 5
                ELSE 6
            END",
            [$search, $search, $prefix, $prefix, '%'.$search.'%', '%'.$search.'%'],
        );
    }

    public function governorateAliases(string $name): array
    {
        return SanaaRegion::matchesGovernorateName($name) ? ['صنعاء', 'أمانة العاصمة'] : [$name];
    }

    private function isSanaaLocationTerm(array $filters): bool
    {
        if (! SanaaRegion::matchesGovernorateName($filters['search'] ?? '')) {
            return false;
        }

        $code = $filters['governorate_code'] ?? '';
        $name = $filters['governorate'] ?? '';

        return $code !== '' ? SanaaRegion::code($code) === SanaaRegion::CODE
            : $name === '' || SanaaRegion::matchesGovernorateName($name);
    }

    public function normalizeArabicSearch(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';

        $value = strtr($value, [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ى' => 'ي', 'ة' => 'ه',
        ]);
        $value = preg_replace('/[ًٌٍَُِّْٰـ]/u', '', $value) ?? $value;
        $value = preg_replace('/\\s+/u', ' ', $value) ?? $value;

        return mb_strtolower(trim($value), 'UTF-8');
    }

    public function normalizedArabicSql(string $column): string
    {
        if (!in_array($column, ['title', 'description', 'address', 'name'], true)) {
            throw new \InvalidArgumentException('Only fixed discovery text columns may be normalized.');
        }
        $expression = "LOWER(COALESCE({$column}, ''))";
        if (DB::getDriverName() === 'pgsql') {
            return "TRANSLATE({$expression}, 'أإآٱىةًٌٍَُِّْٰـ', 'اااايه')";
        }

        foreach ([
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي', 'ة' => 'ه',
            'ً' => '', 'ٌ' => '', 'ٍ' => '', 'َ' => '', 'ُ' => '', 'ِ' => '',
            'ّ' => '', 'ْ' => '', 'ٰ' => '', 'ـ' => '',
        ] as $from => $to) {
            $fromSql = str_replace("'", "''", $from);
            $toSql = str_replace("'", "''", $to);
            $expression = "REPLACE({$expression}, '{$fromSql}', '{$toSql}')";
        }

        return $expression;
    }

    public function validateGeometry(array $validated): void
    {
        if (!empty($validated['type']) && !empty($validated['types'])) {
            throw ValidationException::withMessages(['types' => ['استخدم اختيارًا واحدًا لأنواع العقار.']]);
        }
        foreach (['min_price' => 'max_price', 'min_monthly_rent' => 'max_monthly_rent', 'min_area_m2' => 'max_area_m2'] as $min => $max) {
            if (isset($validated[$min], $validated[$max]) && $validated[$min] > $validated[$max]) {
                throw ValidationException::withMessages(['filters' => ['الحد الأدنى يجب ألا يتجاوز الحد الأعلى.']]);
            }
        }
        $circle = count(array_filter(['latitude', 'longitude', 'radius_km'], fn ($key) => isset($validated[$key])));
        if ($circle !== 0 && $circle !== 3) {
            throw ValidationException::withMessages(['filters' => ['حدد نقطة المركز ونطاق البحث معًا.']]);
        }
        if (isset($validated['area_polygon'])) $this->polygon($validated['area_polygon']);
        $keys = ['south', 'west', 'north', 'east'];
        $provided = collect($keys)->filter(fn (string $key) => isset($validated[$key]));

        if ($provided->isNotEmpty() && $provided->count() !== count($keys)) {
            throw ValidationException::withMessages([
                'bounds' => ['All four map bounds are required together.'],
            ]);
        }

        if ($provided->count() === count($keys)
            && (float) $validated['south'] > (float) $validated['north']) {
            throw ValidationException::withMessages([
                'bounds' => ['The south bound must not exceed the north bound.'],
            ]);
        }
    }

    public function applyBounds(Builder $query, array $validated): void
    {
        if (! isset($validated['south'], $validated['west'], $validated['north'], $validated['east'])) {
            return;
        }

        $south = (float) $validated['south'];
        $west = (float) $validated['west'];
        $north = (float) $validated['north'];
        $east = (float) $validated['east'];

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Match the indexed coordinate expression. The scalar filters
            // below remain the authority for inclusive, decimal bounds.
            $overlap = 'ST_SetSRID(ST_MakePoint(properties.longitude, properties.latitude), 4326) && ST_MakeEnvelope(?, ?, ?, ?, 4326)';
            if ($west <= $east) {
                $query->whereRaw($overlap, [$west, $south, $east, $north]);
            } else {
                $query->where(fn (Builder $wrapped) => $wrapped
                    ->whereRaw($overlap, [$west, $south, 180, $north])
                    ->orWhereRaw($overlap, [-180, $south, $east, $north]));
            }
        }

        $query->whereBetween('latitude', [$south, $north]);

        if ($west <= $east) {
            $query->whereBetween('longitude', [$west, $east]);
            return;
        }

        // A wrapped longitude range crosses the antimeridian.
        $query->where(function (Builder $nested) use ($west, $east) {
            $nested->where('longitude', '>=', $west)
                ->orWhere('longitude', '<=', $east);
        });
    }

    public function applyGeometry(Builder $query, array $filters): void
    {
        $this->applyBounds($query, $filters);
        $this->applyPolygon($query, $filters);
        if (! isset($filters['latitude'], $filters['longitude'], $filters['radius_km'])) return;
        $lat = (float) $filters['latitude'];
        $lon = (float) $filters['longitude'];
        $radius = (float) $filters['radius_km'];
        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->whereNotNull('location')->whereRaw(
                'ST_DWithin(location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?)',
                [$lon, $lat, $radius * 1000],
            );
        } else {
            // SQLite test path uses the same spherical distance as nearby().
            $query->whereRaw(
                '(6371 * 2 * ASIN(MIN(1, SQRT(POWER(SIN(RADIANS(latitude - ?) / 2), 2) + COS(RADIANS(?)) * COS(RADIANS(latitude)) * POWER(SIN(RADIANS(longitude - ?) / 2), 2))))) <= CAST(? AS REAL)',
                [$lat, $lat, $lon, $radius],
            );
        }
    }

    public function applyPolygonForNearby(Builder $query, array $filters): void
    {
        $this->applyBounds($query, $filters);
        $this->applyPolygon($query, $filters);
    }

    private function polygon(string $encoded): array
    {
        try { $ring = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { $ring = null; }
        $valid = is_array($ring) && array_is_list($ring) && count($ring) >= 4 && count($ring) <= 81;
        if ($valid) foreach ($ring as $point) {
            if (!is_array($point) || !array_is_list($point) || count($point) !== 2 || !is_numeric($point[0]) || !is_numeric($point[1])
                || !is_finite((float)$point[0]) || !is_finite((float)$point[1]) || abs((float)$point[0]) > 180 || abs((float)$point[1]) > 90) { $valid = false; break; }
        }
        if ($valid) $valid = abs($ring[0][0] - $ring[count($ring)-1][0]) < 1.0e-9 && abs($ring[0][1] - $ring[count($ring)-1][1]) < 1.0e-9;
        if (!$valid) throw ValidationException::withMessages(['area_polygon' => ['حدود المنطقة المرسومة غير صالحة. أعد تحديدها على الخريطة.']]);
        return array_map(fn ($point) => [(float)$point[0], (float)$point[1]], $ring);
    }

    private function applyPolygon(Builder $query, array $filters): void
    {
        if (!isset($filters['area_polygon'])) return;
        $ring = $this->polygon($filters['area_polygon']);
        $this->applyBounds($query, [
            'south' => min(array_column($ring, 1)), 'west' => min(array_column($ring, 0)),
            'north' => max(array_column($ring, 1)), 'east' => max(array_column($ring, 0)),
        ]);
        if (DB::connection()->getDriverName() === 'pgsql') {
            $json = json_encode(['type' => 'Polygon', 'coordinates' => [$ring]], JSON_THROW_ON_ERROR);
            $query->whereNotNull('location')->whereRaw('ST_Covers(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), location::geometry)', [$json]);
        } else {
            // SQLite is disposable-test only. Match the map's even/odd ring rule.
            DB::connection()->getPdo()->sqliteCreateFunction('discovery_inside_ring', function ($lat, $lon, $json): int {
                if ($lat === null || $lon === null) return 0;
                $points = json_decode($json, true); $inside = false;
                for ($i = 0, $j = count($points)-1; $i < count($points); $j = $i++) {
                    [$xi, $yi] = $points[$i]; [$xj, $yj] = $points[$j];
                    $cross = ($lon-$xi)*($yj-$yi)-($lat-$yi)*($xj-$xi);
                    if (abs($cross) < 1.0e-10 && $lon >= min($xi,$xj) && $lon <= max($xi,$xj) && $lat >= min($yi,$yj) && $lat <= max($yi,$yj)) return 1;
                    if (($yi > $lat) !== ($yj > $lat) && $lon < ($xj-$xi)*($lat-$yi)/($yj-$yi)+$xi) $inside = !$inside;
                }
                return $inside ? 1 : 0;
            }, 3);
            $query->whereRaw('discovery_inside_ring(latitude, longitude, ?) = 1', [json_encode($ring, JSON_THROW_ON_ERROR)]);
        }
    }
}
