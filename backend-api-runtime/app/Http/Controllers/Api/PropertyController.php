<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\SerializesPropertyCards;
use App\Http\Controllers\Concerns\SerializesSessionUser;
use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\ListingDocument;
use App\Models\AdvertiserRating;
use App\Models\ListingComment;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\BrokerRankingService;
use App\Services\AuditLogService;
use App\Services\CategoryListingFeatures;
use App\Services\CloudAssetStorageService;
use App\Services\RegionService;
use App\Services\ListingWorkflowService;
use App\Services\PropertyAssetService;
use App\Services\PropertyIdentityService;
use App\Services\PropertySaiService;
use App\Services\PropertyPriceReductionService;
use App\Services\SanaaRegion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

use function Illuminate\Support\defer;

class PropertyController extends Controller
{
    use SerializesPropertyCards;
    use SerializesSessionUser;

    private const TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'land', 'shop', 'office', 'farm'];
    private const PURPOSES = ['sale', 'rent'];
    private const TENURE_TYPES = ['freehold', 'waqf'];
    private const SALE_TENURE_PROPERTY_TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'land', 'farm'];
    private const AREA_UNITS = [
        'sqm' => 1.0,
        'libna_sanaani' => 44.44,
        'libna_dhamari' => 114.49,
        'qasaba_taizi_ashari' => 20.25,
        'qasaba_taizi_hadawi' => 29.16,
        'qasaba_ibbi' => 56.25,
    ];
    private const FACADES = ['north', 'south', 'east', 'west', 'northeast', 'northwest', 'southeast', 'southwest', 'multiple'];
    private const RESIDENTIAL_TYPES = ['apartment', 'floor', 'house', 'villa'];
    private const STRUCTURE_TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'shop', 'office'];

    public function __construct(
        private readonly ApiTokenService $tokens,
        private readonly AuditLogService $audit,
        private readonly CloudAssetStorageService $storage,
        private readonly RegionService $regions,
        private readonly PropertyAssetService $assets,
        private readonly PropertyIdentityService $identity,
        private readonly ListingWorkflowService $workflow,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $map = $request->validate([
            'representation' => ['sometimes', Rule::in(['markers'])],
            'viewport' => ['sometimes', 'boolean'],
            'view_south' => ['sometimes', 'required', 'numeric', 'between:-90,90'],
            'view_west' => ['sometimes', 'required', 'numeric', 'between:-180,180'],
            'view_north' => ['sometimes', 'required', 'numeric', 'between:-90,90'],
            'view_east' => ['sometimes', 'required', 'numeric', 'between:-180,180'],
        ]);
        $validated = $request->validate($this->filterRules());
        $markers = isset($map['representation']);
        $viewport = $markers && $request->boolean('viewport');
        $viewBounds = [];
        foreach (['south', 'west', 'north', 'east'] as $edge) {
            if (isset($map['view_'.$edge])) $viewBounds[$edge] = $map['view_'.$edge];
        }
        if (($viewBounds !== [] && (! $markers || count($viewBounds) !== 4))
            || ($viewport && ! isset($validated['south'], $validated['west'], $validated['north'], $validated['east']))) {
            throw ValidationException::withMessages(['bounds' => ['Viewport discovery requires all four bounds.']]);
        }
        $this->validateBounds($viewBounds);
        $perPage = max(1, min((int) ($request->input('per_page', 20)), 50));
        $serialize = fn (Property $property) => $this->summaryData($property, $request, knownPublic: true, mapMarkers: $markers);

        if ($request->boolean('ranked_search')) {
            $version = (int) ($request->validate(['ranking_version' => ['sometimes', 'integer', 'in:1,2']])['ranking_version'] ?? 1);
            $page = app(\App\Services\RankedPropertyDiscoveryService::class)->page($validated,
                max(1, (int) $request->input('page', 1)), $perPage, (string) $request->input('sort', 'latest'), $version,
                markers: $markers, viewBounds: $viewBounds, strictViewport: $viewport);
            return $this->discoveryResponse(array_map(fn ($row) => array_merge(
                $serialize($row['property']), ['discovery_match' => $row['match']]), $page['rows']), $page['meta'], $markers)
                ->header('X-Aqer-Ranked-Contract', (string) $version);
        }

        $query = app(\App\Services\PropertyDiscoveryFilterService::class)->publicQuery();
        $query->with($markers ? ['images' => fn ($relation) => $relation->limit(1)] : ['images']);
        $this->applyFilters($query, $validated);
        $this->validateBounds($validated);
        $geometry = app(\App\Services\PropertyDiscoveryFilterService::class);
        $geometry->applyGeometry($query, $validated);
        $geometry->applyBounds($query, $viewBounds);

        $sort = (string) $request->input('sort', 'latest');
        app(\App\Services\PropertyDiscoveryFilterService::class)->applySearchOrdering($query, $validated, $sort);
        match ($sort) {
            'price_asc' => $query->orderBy('price')->orderByDesc('id'),
            'price_desc' => $query->orderByDesc('price')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $store = config('background.discovery_search_cache');
        $cacheCatalog = config('background.discovery_cache_public_feeds') && $validated === [];
        if (! $markers && $store && (! empty($validated['search']) || $cacheCatalog)) {
            ksort($validated);
            $generation = \App\Services\PropertyDiscoveryFilterService::nearbyVisibilityGeneration();
            $pageNumber = max(1, (int) $request->query('page', 1));
            $key = 'discovery-search-v3:'.hash('sha256', json_encode([
                $generation, $validated, $sort, $perPage, $pageNumber,
            ], JSON_THROW_ON_ERROR));
            $cache = Cache::store($store);
            $ttl = ($cacheCatalog || array_keys($validated) === ['search'])
                ? (int) config('background.discovery_cache_seconds', 15) : 15;
            $result = $this->cachedDiscoveryIds($cache, $key, $ttl,
                fn () => $this->searchQuerySnapshot($query, $perPage, $pageNumber));
            $gotCachedPage = $result !== null;
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $result ??= $this->searchQuerySnapshot($query, $perPage, $pageNumber);
                // Recheck filters as well as visibility. A cached ID must never
                // bypass a changed price, category or private publication state.
                $rows = (clone $query)->reorder()->whereIntegerInRaw('properties.id', $result['ids'])->get()->keyBy('id');
                if ($rows->count() === count($result['ids'])) {
                    if ($attempt > 0 && $gotCachedPage) $this->putDiscoverySnapshot($cache, $key, $ttl, $result);
                    $items = collect($result['ids'])->map(fn (int $id) => $rows->get($id));
                    break;
                }
                $result = null;
            }
        }
        if (! isset($items)) {
            $page = $query->paginate($perPage);
            $items = collect($page->items());
            $result = $this->searchPageSnapshot($page);
            if (isset($cache)) $this->putDiscoverySnapshot($cache, $key, $ttl, $result);
        }
        return $this->discoveryResponse($items->map($serialize)->values()->all(), $result['meta'], $markers);
    }

    private function discoveryResponse(array $rows, array $meta, bool $markers): JsonResponse
    {
        if ($markers) $meta['map_contract'] = 1;
        if (config('ai_semantic.enabled')) $meta['semantic_experiment'] = true;
        $response = response()->json(['data' => $rows, 'meta' => $meta])
            ->header('X-Aqer-Filter-Contract', '2')->header('X-Aqer-Category-Filters', '1');
        if ($markers) {
            $response->header('X-Aqer-Map-Contract', '1')->header('Cache-Control', 'private, no-store');
        }

        return $response;
    }

    private function cachedDiscoveryIds(\Illuminate\Cache\Repository $cache, string $key, int $ttl, \Closure $load): ?array
    {
        if ($ttl > 15 && config('background.discovery_cache_public_feeds')) {
            $snapshot = $cache->get($key);
            if ($snapshot !== null) {
                $freshUntil = $snapshot['fresh_until'];
                if ($freshUntil <= now()->timestamp) {
                    defer(function () use ($cache, $key, $ttl, $load, $freshUntil): void {
                        $cache->lock($key.':load', 45)->get(function () use ($cache, $key, $ttl, $load, $freshUntil): void {
                            if (($cache->get($key)['fresh_until'] ?? 0) === $freshUntil) {
                                $this->putDiscoverySnapshot($cache, $key, $ttl, $load());
                            }
                        });
                    }, $key);
                }
                return $snapshot['value'];
            }

            try {
                return $cache->lock($key.':load', 45)->block(2, function () use ($cache, $key, $ttl, $load) {
                    $snapshot = $cache->get($key);
                    if ($snapshot !== null) return $snapshot['value'];

                    $value = $load();
                    $this->putDiscoverySnapshot($cache, $key, $ttl, $value);
                    return $value;
                });
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                return $cache->get($key)['value'] ?? null;
            }
        }
        $result = $cache->get($key);
        if ($result !== null) return $result;

        try {
            return $cache->lock($key.':load', 45)->block(1, fn () => $cache->remember($key, $ttl, $load));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $cache->get($key);
        }
    }

    private function putDiscoverySnapshot(\Illuminate\Cache\Repository $cache, string $key, int $ttl, array $value): void
    {
        if ($ttl > 15 && config('background.discovery_cache_public_feeds')) {
            $cache->put($key, ['fresh_until' => now()->timestamp + $ttl, 'value' => $value], $ttl * 5);
        } else {
            $cache->put($key, $value, $ttl);
        }
    }

    private function searchQuerySnapshot(Builder $query, int $perPage, int $page): array
    {
        // Rank and count the visible matches together before hydrating the page.
        $rows = (clone $query)->toBase()->select('properties.id')->selectRaw('COUNT(*) OVER () AS discovery_total')
            ->forPage($page, $perPage)->get();
        $total = (int) ($rows->first()->discovery_total ?? ($page === 1 ? 0 : $query->toBase()->getCountForPagination()));

        return ['ids' => $rows->pluck('id')->map(fn ($id) => (int) $id)->all(), 'meta' => [
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
            'total' => $total,
        ]];
    }

    private function searchPageSnapshot(\Illuminate\Pagination\LengthAwarePaginator $page): array
    {
        return ['ids' => collect($page->items())->pluck('id')->all(), 'meta' => [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]];
    }

    public function inventoryVersion(): JsonResponse
    {
        $revision = (int) \App\Services\PropertyDiscoveryFilterService::nearbyVisibilityGeneration();
        return response()->json(['data' => ['revision' => $revision]])->header('Cache-Control', 'no-store');
    }

    public function visible(Request $request): JsonResponse
    {
        $input = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:30'],
            'ids.*' => ['required', 'integer', 'distinct', 'min:1', 'max:9223372036854775807'],
        ]);

        $ids = app(\App\Services\PropertyDiscoveryFilterService::class)->publicQuery()
            ->whereKey($input['ids'])->pluck('id')->map(fn ($id) => (int) $id);

        return response()->json(['data' => ['property_ids' => $ids]])
            ->header('Cache-Control', 'no-store');
    }

    private function visibleCachedRows(array $rows): array
    {
        if (!$rows) return [];
        // Local spatial caches on other API workers may predate a committed sale.
        $visible = Property::query()->publiclyVisible()->whereIntegerInRaw('id',array_column($rows,'id'))->pluck('id')->flip();
        return array_values(array_filter($rows, fn ($row) => $visible->has($row['id'])));
    }

    public function nearby(Request $request): JsonResponse
    {
        // Ranked consumers use exactly the same ordered pages and summary
        // contract as the list. Legacy viewport exploration retains its scope.
        if ($request->boolean('ranked_search')) return $this->index($request);
        $validated = $request->validate(array_merge($this->filterRules(), [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'radius_km' => ['nullable', 'numeric', 'min:0.1', 'max:100'],
            'viewport' => ['sometimes', 'boolean'],
            'south' => ['nullable', 'numeric', 'between:-90,90'],
            'west' => ['nullable', 'numeric', 'between:-180,180'],
            'north' => ['nullable', 'numeric', 'between:-90,90'],
            'east' => ['nullable', 'numeric', 'between:-180,180'],
        ]));

        $latitude = (float) $validated['latitude'];
        $longitude = (float) $validated['longitude'];
        $radiusKm = (float) ($validated['radius_km'] ?? 30);
        $validated['radius_km'] = $radiusKm;

        $this->validateBounds($validated);
        $viewport = (bool) ($validated['viewport'] ?? false);
        if ($viewport && ! isset($validated['south'], $validated['west'], $validated['north'], $validated['east'])) {
            throw ValidationException::withMessages(['bounds' => ['Viewport discovery requires all four bounds.']]);
        }
        if (DB::connection()->getDriverName() === 'pgsql') {
            $cacheFacts = $validated;
            ksort($cacheFacts);
            $cacheKey = 'public-nearby-v3:'.hash(
                'sha256',
                \App\Services\PropertyDiscoveryFilterService::nearbyVisibilityGeneration().':'
                    .json_encode($cacheFacts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            );
            $shared = config('background.discovery_cache_public_feeds')
                && array_diff(array_keys($cacheFacts), ['latitude', 'longitude', 'radius_km']) === []
                ? config('background.discovery_search_cache') : null;
            if ($shared) $cacheKey .= ':shared-v2:'.hash('sha256', $request->getSchemeAndHttpHost());
            $cache = Cache::store($shared ?: 'file');
            $cached = $shared ? null : $cache->get($cacheKey);
            if (is_array($cached)) {
                return response()->json(['data' => $this->visibleCachedRows($cached)], 200, [
                    'Cache-Control' => 'public, max-age=0, must-revalidate',
                    'X-Aqer-Nearby-Cache' => 'HIT',
                    'X-Aqer-Filter-Contract' => '2',
                ]);
            }

            $load = function () use ($validated, $longitude, $latitude, $radiusKm, $viewport, $request): array {
                $query = app(\App\Services\PropertyDiscoveryFilterService::class)
                    ->publicQuery()
                    ->with('primaryImage');
                $this->applyFilters($query, $validated);
                app(\App\Services\PropertyDiscoveryFilterService::class)->applyPolygonForNearby($query, $validated);

                $pointSql = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography';
                $distanceSql = "ST_Distance(location, {$pointSql})";

                return $query
                    ->select('properties.*')
                    ->selectRaw("{$distanceSql} AS distance_m", [$longitude, $latitude])
                    ->whereNotNull('location')
                    ->when(! $viewport, fn (Builder $nearby) => $nearby->whereRaw(
                        "ST_DWithin(location, {$pointSql}, ?)", [$longitude, $latitude, $radiusKm * 1000],
                    ))
                    ->orderBy('distance_m')
                    ->orderByDesc('id')
                    ->limit(250)
                    ->get()
                    ->map(fn (Property $property) => array_merge(
                        $this->nearbyData($property, $request),
                        ['distance_km' => round(((float) $property->distance_m) / 1000, 2)],
                    ))
                    ->values()
                    ->all();
            };

            if ($shared) {
                $ttl = (int) config('background.discovery_cache_seconds', 15);
                $cachedRows = $this->cachedDiscoveryIds($cache, $cacheKey, $ttl, $load);
                $properties = $cachedRows === null ? $load() : $this->visibleCachedRows($cachedRows);
                return response()->json(['data' => $properties], 200, [
                    'Cache-Control' => 'public, max-age=0, must-revalidate',
                    'X-Aqer-Nearby-Cache' => $cachedRows === null ? 'MISS' : 'HIT',
                    'X-Aqer-Filter-Contract' => '2',
                ]);
            }

            try {
                $properties = $cache->lock($cacheKey.':lock', 12)->block(
                    12,
                    function () use ($cache, $cacheKey, $load): array {
                        $cached = $cache->get($cacheKey);
                        if (is_array($cached)) return $this->visibleCachedRows($cached);

                        $properties = $load();
                        $cache->put($cacheKey, $properties, 10);

                        return $properties;
                    },
                );
            } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
                $properties = $load();
            }

            return response()->json(['data' => $properties], 200, [
                'Cache-Control' => 'public, max-age=0, must-revalidate',
                'X-Aqer-Nearby-Cache' => 'MISS',
                'X-Aqer-Filter-Contract' => '2',
            ]);
        }

        // SQLite is used only by the automated test suite. Production uses the
        // PostGIS branch above so the spatial index remains effective at scale.
        $query = app(\App\Services\PropertyDiscoveryFilterService::class)
            ->publicQuery()
            ->with('primaryImage');
        $this->applyFilters($query, $validated);
        app(\App\Services\PropertyDiscoveryFilterService::class)->applyPolygonForNearby($query, $validated);

        $properties = $query->limit(1000)->get()
            ->map(function (Property $property) use ($latitude, $longitude, $request) {
                $distanceKm = $this->distanceKm(
                    $latitude,
                    $longitude,
                    (float) $property->latitude,
                    (float) $property->longitude,
                );

                return array_merge($this->nearbyData($property, $request), [
                    'distance_km' => round($distanceKm, 2),
                ]);
            })
            ->filter(fn (array $property) => $viewport || $property['distance_km'] <= $radiusKm)
            ->sortBy('distance_km')
            ->values()
            ->take(250);

        return response()->json(['data' => $properties])->header('X-Aqer-Filter-Contract', '2');
    }

    public function marketplace(Request $request): JsonResponse
    {
        $discovery = app(\App\Services\PropertyDiscoveryFilterService::class);
        $rules = $discovery->rules();
        foreach (['latitude', 'longitude', 'radius_km', 'south', 'west', 'north', 'east', 'area_polygon'] as $key) unset($rules[$key]);
        $v = $request->validate(array_merge($rules, [
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'between:0,100000']]));
        $filters = $v;
        unset($filters['latitude'], $filters['longitude'], $filters['accuracy_m']);
        $discovery->validateGeometry($filters);
        $filters = app(\App\Services\DynamicPropertySchema::class)->filters($filters);
        $regionalContext = $v;
        if (! isset($regionalContext['governorate_code']) && SanaaRegion::matchesGovernorateName($regionalContext['governorate'] ?? '')) {
            $regionalContext['governorate_code'] = SanaaRegion::CODE;
        }
        $context = app(\App\Services\MarketplaceContextService::class)->resolve($regionalContext);
        $context['purpose'] = $filters['purpose'] ?? null;
        $context['filters'] = $filters;
        $base = $this->publicQuery()->without('images');
        if ($context['governorate_code'] === null) $base->whereRaw('1=0');
        else {
            $regionalFilters = array_replace($filters, ['governorate' => $context['governorate']]);
            if ($context['governorate_code'] === SanaaRegion::CODE || isset($v['governorate_code']) || isset($v['latitude'], $v['longitude'])) {
                $regionalFilters['governorate_code'] = $context['governorate_code'];
            }
            $this->applyFilters($base, $regionalFilters);
        }
        $sectionRows = $this->marketplaceSections($base, $v['purpose'] ?? null, $regionalFilters ?? null);
        if (isset($v['latitude'],$v['longitude'])) {
            $nearby=$this->publicQuery()->without('images');
            $nearbyFilters=$filters;unset($nearbyFilters['governorate'], $nearbyFilters['governorate_code']);$this->applyFilters($nearby,$nearbyFilters);
            $lat=(float)$v['latitude'];$lon=(float)$v['longitude'];
            if(DB::getDriverName()==='pgsql'){
                $point='ST_SetSRID(ST_MakePoint(?, ?),4326)::geography';
                $nearby->whereRaw("ST_DWithin(location::geography, $point, ?)",[$lon,$lat,30000])
                    ->orderByRaw("ST_Distance(location::geography, $point)",[$lon,$lat]);
                $nearbyRows=$nearby->limit(6)->get();
            }else{
                $nearbyRows=$nearby->limit(1000)->get()->filter(fn($p)=>$this->distanceKm($lat,$lon,(float)$p->latitude,(float)$p->longitude)<=30)
                    ->sortBy(fn($p)=>$this->distanceKm($lat,$lon,(float)$p->latitude,(float)$p->longitude))->take(6);
            }
            $sectionRows['nearby'] = $nearbyRows;
        }

        $listings = new EloquentCollection();
        foreach ($sectionRows as $rows) {
            $listings = $listings->merge($rows);
        }
        $listings->load('images');
        $summaries = $listings->mapWithKeys(fn (Property $listing) => [
            $listing->getKey() => $this->summaryData($listing, $request, knownPublic: true),
        ]);
        $sections = array_map(
            fn (EloquentCollection $rows) => $rows->map(fn (Property $listing) => $summaries->get($listing->getKey()))->values()->all(),
            $sectionRows,
        );

        $purposeOrder=count($sections['rent'])>count($sections['sale'])?['rent','sale']:['sale','rent'];
        $sectionOrder=array_values(array_filter(array_merge(['nearby','spotlight','latest'],$purposeOrder),fn($key)=>!empty($sections[$key])));
        $governorate = $context['governorate'];
        $brokers = [];
        if ($governorate !== null && ! config('app.marketplace_catalog_only')) {
            $brokers = app(BrokerRankingService::class)->marketplaceBrokers($governorate,
                (bool) config('background.discovery_cache_public_feeds'));
        }
        return response()->json(['data' => ['context' => $context, 'sections' => $sections, 'section_order'=>$sectionOrder, 'brokers' => $brokers]])
            ->header('X-Aqer-Filter-Contract', '2');
    }

    private function marketplaceSections(Builder $base, ?string $purpose, ?array $regionalFilters): array
    {
        $asOf = now();
        $load = static function (array $columns = ['*']) use ($base, $purpose, $asOf): array {
            $sections = [];
            foreach (['spotlight', 'latest', 'sale', 'rent'] as $section) {
                $query = clone $base;
                if ($section === 'spotlight') $query->where('spotlight_until', '>', $asOf);
                if ($section === 'sale' || $section === 'rent') {
                    if ($purpose !== null && $section !== $purpose) {
                        $sections[$section] = new EloquentCollection();
                        continue;
                    }
                    $query->where('purpose', $section);
                }
                $sections[$section] = $query->latest('id')->limit(6)->get($columns);
            }
            return $sections;
        };

        $store = config('background.discovery_search_cache');
        // Cache section IDs for unfiltered regions. Time-sensitive filter combinations keep their live query path.
        if (! $store || ! config('background.discovery_cache_public_feeds') || $regionalFilters === null
            || array_diff(array_keys($regionalFilters), ['governorate', 'governorate_code']) !== []) {
            return $load();
        }

        ksort($regionalFilters);
        $revision = \App\Services\PropertyDiscoveryFilterService::nearbyVisibilityGeneration();
        $key = 'discovery-market-sections-v2:'.hash('sha256', json_encode([$revision, $regionalFilters], JSON_THROW_ON_ERROR));
        $cache = Cache::store($store);
        $ttl = (int) config('background.discovery_cache_seconds', 15);
        $snapshot = static fn (array $rows) => array_map(static fn (EloquentCollection $listings) => $listings->modelKeys(), $rows);
        $ids = $this->cachedDiscoveryIds($cache, $key, $ttl, static fn () => $snapshot($load(['properties.id'])));
        if ($ids !== null) {
            $uniqueIds = array_unique(array_merge(...array_values($ids)));
            $visible = $uniqueIds === [] ? new EloquentCollection()
                : (clone $base)->whereIntegerInRaw('properties.id', $uniqueIds)->get()->keyBy('id');
            if ($visible->count() === count($uniqueIds)) {
                $sections = array_map(static fn (array $sectionIds) => new EloquentCollection(array_map(
                    static fn ($id) => $visible->get($id), $sectionIds)), $ids);
                if ($sections['spotlight']->every(fn (Property $listing) => $listing->spotlight_until?->gt($asOf) === true)) {
                    return $sections;
                }
            }
        }

        $sections = $load();
        $this->putDiscoverySnapshot($cache, $key, $ttl, $snapshot($sections));
        return $sections;
    }

    public function marketplaceLocations(): JsonResponse
    {
        return response()->json(['data' => app(\App\Services\MarketplaceContextService::class)->locations()]);
    }

    public function marketplaceLocationContext(Request $request): JsonResponse
    {
        $input = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy_m' => ['nullable', 'numeric', 'between:0,100000'],
        ]);
        return response()->json(['data' => app(\App\Services\MarketplaceContextService::class)->resolve($input)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function marketplaceAddressSearch(Request $request, \App\Services\GoogleMapAddressSearch $search): JsonResponse
    {
        $input = $request->validate(['address' => ['required', 'string', 'min:2', 'max:120']]);
        $matches = $search->find(trim($input['address']));

        return response()->json(['available' => $matches !== null, 'data' => $matches ?? []])
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Property $property): JsonResponse
    {
        $catalogOnly = (bool) config('app.marketplace_catalog_only');
        $user = $catalogOnly ? null : $this->tokens->authenticate($request, false);
        $isOwner = $user !== null && (int) $property->user_id === (int) $user->id;
        abort_unless($isOwner || $property->isPubliclyVisible(), 404);

        $property->load('images');

        $similar = $this->publicQuery()
            ->where('id', '!=', $property->id)
            ->where('type', $property->type)
            ->orderByRaw('ABS(price - ?) asc', [(float) $property->price])
            ->limit(6)
            ->get()
            ->map(fn (Property $item) => $this->summaryData($item, $request, knownPublic: true))
            ->values();

        return response()->json([
            'data' => array_merge($this->detailData($property, $request, $isOwner, $catalogOnly), [
                'is_owner' => $isOwner,
                'similar' => $similar,
            ]),
        ]);
    }

    public function mine(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $perPage = max(1, min((int) $request->input('per_page', 20), 50));
        $filters = $request->validate([
            'collection' => ['sometimes', Rule::in(['active', 'completed', 'all'])],
            'completion' => ['sometimes', Rule::in(['all', 'sold', 'rented'])],
        ]);
        // Older 1868 clients do not have a completed-listings destination.
        // Preserve their complete owned list; the new UI opts into active.
        $collection = $filters['collection'] ?? 'all';
        $completion = $filters['completion'] ?? 'all';
        if ($completion !== 'all' && $collection !== 'completed') {
            throw ValidationException::withMessages(['completion' => ['تصفية حالة الإكمال متاحة لقائمة العقارات المكتملة.']]);
        }
        $workspaceView = $request->input('view') === 'workspace';
        $page = Property::query()
            ->with($workspaceView ? ['images', 'documents', 'latestPriceEvent', 'currentSaiTerm'] : ['images', 'latestPriceEvent'])
            ->where('user_id', $user->id)
            ->when($collection === 'active', fn (Builder $query) => $query->notCompleted())
            ->when($collection === 'completed', fn (Builder $query) => $query->completed())
            ->when($completion !== 'all', fn (Builder $query) => $query->where('availability_status', $completion))
            ->latest('id')
            ->paginate($perPage);

        if ($workspaceView) {
            $ids=collect($page->items())->pluck('id');
            $favorites=DB::table('property_favorites')->whereIn('property_id',$ids)->groupBy('property_id')->selectRaw('property_id, COUNT(*) AS total')->pluck('total','property_id');
            $conversations=DB::table('message_threads')->whereIn('property_id',$ids)->groupBy('property_id')->selectRaw('property_id, COUNT(*) AS total')->pluck('total','property_id');
            $viewings=DB::table('viewing_bookings')->where('target_type','property')->whereIn('target_id',$ids)->groupBy('target_id')->selectRaw('target_id, COUNT(*) AS total')->pluck('total','target_id');
            foreach ($page->items() as $property) {
                $property->setAttribute('favorite_count',(int)$favorites->get($property->id,0));
                $property->setAttribute('conversation_count',(int)$conversations->get($property->id,0));
                $property->setAttribute('viewing_count',(int)$viewings->get($property->id,0));
            }
        }

        return response()->json([
            'data' => collect($page->items())
                ->map(fn (Property $property) => $workspaceView
                    ? $this->mineWorkspaceData($property, $request)
                    : $this->detailData($property, $request))
                ->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'collection' => $collection,
                'completion' => $completion,
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function listingAccess(Request $request): JsonResponse
    {
        $data = app(\App\Services\ListingAccessService::class)->metadata($request->user());
        if (\App\Services\ListingVideoIntake::enabled()) {
            $data['video_limits'] = ['max_bytes'=>(int) config('listing_video.max_bytes'),
                'max_seconds'=>(int) config('listing_video.max_seconds'), 'types'=>\App\Services\ListingVideoIntake::MIMES];
        }
        return response()->json(['data'=>$data]);
    }

    public function quotePriceReduction(Request $request, Property $property, PropertyPriceReductionService $prices): JsonResponse
    {
        $prices->assertOwnerScope($request->user(), $property);
        $validated = $request->validate(['new_price' => PropertyPriceReductionService::AMOUNT_RULES]);
        return response()->json(['data' => $prices->preview($request->user(), $property, $validated['new_price'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirmPriceReduction(Request $request, Property $property, PropertyPriceReductionService $prices): JsonResponse
    {
        $prices->assertOwnerScope($request->user(), $property);
        $validated = $request->validate([
            'preview_id' => ['required', 'string', 'max:8192'],
            'new_price' => ['prohibited'], 'expected_price' => ['prohibited'], 'expected_sai_term_id' => ['prohibited'],
        ]);
        $receipt = $prices->confirm($request->user(), $property, $validated['preview_id'], $request);
        $listing = $receipt['property'];
        // Use the same public Sai fields as the financial read, retaining the
        // detail contract's monthly display basis for historical rent records.
        $receipt['property'] = array_merge($this->detailData($listing, $request, true),
            array_intersect_key($this->publicPriceData($listing, $listing->currentSaiTerm),
                array_flip(['sai', 'price_display_note'])));
        $receipt['property']['is_owner'] = true;
        return response()->json(['data' => $receipt])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user=$request->user();$this->assertAdvertiserCanCreateDraft($user);
        $request->validate(['editor_draft_key'=>['nullable','uuid']]);
        if ($request->input('editor_draft_key')) {
            $draft=app(\App\Services\ListingEditorDraftService::class)->owned($user,$request->input('editor_draft_key'));
            if ($draft->property_id) return $this->update($request,Property::query()->findOrFail($draft->property_id));
        }
        $this->prepareFinancialListingInput($request, null);
        $validated=$request->validate($this->listingRules(false));
        $validated=$this->normalizeListingFields($validated,null,false);
        $validated = app(CategoryListingFeatures::class)->normalizeWrite($validated);
        $this->assertV2ListingCompleteness($validated);
        $validated=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'listing',$validated,newType:'property');
        $cell=$this->regions->assertListingAllowed($user,(float)$validated['latitude'],(float)$validated['longitude']);
        $asset=$this->identity->resolveOrCreateAsset($user,$validated);
        $this->assets->assertPurposeNotBlocked($asset,(string)$validated['purpose']);
        $storedPublic=[];$storedPrivate=[];
        try{
            $property=DB::transaction(function()use($request,$validated,$user,$cell,$asset,&$storedPublic,&$storedPrivate){
                $lockedUser=User::query()->lockForUpdate()->findOrFail($user->id);
                app(\App\Services\ContentModeration\CapabilityRestriction::class)->lockAndAssert($lockedUser, 'publication');
                if ($request->input('editor_draft_key')) {
                    $lockedDraft=app(\App\Services\ListingEditorDraftService::class)->owned($lockedUser,$request->input('editor_draft_key'),true);
                    // The initial lookup happens before this account lock. Recheck after waiting for a concurrent create.
                    abort_if($lockedDraft->property_id !== null,409,'أُنشئ الإعلان بالفعل. أعد فتح المسودة الحالية.');
                }
                $property=new Property(array_merge($this->listingPayload($validated,false),['user_id'=>$user->id,'property_asset_id'=>$asset->id,'geo_cell_id'=>$cell?->id,'owner_key'=>null,'status'=>'draft','review_status'=>'draft']));
                $this->applyFinancialListingFields($request, $property);
                $property->save();
                app(\App\Services\ContentModeration\ContentModerationWriteService::class)->bind($request,$property,'listing');
                $this->syncLocation($property);$this->storeImages($request,$property,0,$storedPublic);app(\App\Services\ListingEditorDraftService::class)->attach($request,$property);$this->storeProofDocuments($request,$property,$user,$storedPrivate);
                $this->audit->record($user,'listing.created',$property,['purpose'=>$property->purpose,'status'=>'draft','property_asset_id'=>$asset->id],$request,$user->id);
                return $property->fresh(['images','documents','propertyAsset']);
            });
        }catch(Throwable $e){$this->deletePaths($storedPublic);$this->deletePrivatePaths($storedPrivate);throw $e;}
        if ($request->boolean('submit_for_review')) {
            $property = $this->workflow->submit($user, $property, $request);
            return response()->json(['message'=>$property->status === 'published' ? 'تم نشر الإعلان.' : 'تم إرسال الإعلان للمراجعة.','data'=>$this->detailData($property,$request)],201);
        }
        return response()->json(['message'=>'تم حفظ الإعلان كمسودة.','data'=>$this->detailData($property,$request)],201);
    }

    public function update(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */$user=$request->user();$this->assertOwner($property,$user);
        abort_unless($user->canManageExistingListings() && $user->support_publication_hold_case_id === null, 403);
        abort_unless($property->ownerCanEdit(),409,'This listing cannot be edited in its current review state.');
        // Validate only the explicitly public text before opening the transaction.
        // This keeps pending-review receipts durable and files/financial input untouched.
        $textRules=array_intersect_key($this->listingRules(true),array_flip(\App\Services\ContentModeration\ContentModerationService::SURFACES['listing']));
        $text=$request->validate($textRules);
        $moderated=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'listing',array_merge($property->only(array_keys($textRules)),$text),$property);
        $request->merge(array_intersect_key($moderated,$text));
        $replaceImages=$request->boolean('replace_images');
        $storedPublic=[];$storedPrivate=[];$oldImages=collect();
        try{$property=DB::transaction(function()use($request,$property,$replaceImages,$user,&$storedPublic,&$storedPrivate,&$oldImages){
            User::query()->lockForUpdate()->findOrFail($user->id);$property=Property::query()->lockForUpdate()->findOrFail($property->id);
            abort_unless($property->ownerCanEdit(),409);
            // A text/facts edit must not reinterpret historical rent data. Only
            // explicit financial input (or a changed purpose) runs that contract.
            $financialEdit = $request->hasAny(['price','monthly_rent','rental_term_months','advance_months','rental_conditions','price_display_mode'])
                || ($request->has('purpose') && (string)$request->input('purpose') !== (string)$property->purpose);
            if ($financialEdit) $this->prepareFinancialListingInput($request, $property);
            $validated = $request->validate($this->listingRules(true));
            if (!$replaceImages && $property->images()->count() + count($request->file('images', [])) > 12) {
                throw ValidationException::withMessages(['images'=>['A listing may contain at most 12 images.']]);
            }
            if ($property->documents()->count() + count($request->file('proof_documents', [])) > 5) {
                throw ValidationException::withMessages(['proof_documents'=>['A listing may contain at most 5 proof documents.']]);
            }
            if ($replaceImages) $oldImages = $property->images()->get();
            $validated = $this->normalizeListingFields($validated, $property, true);
            $validated = app(CategoryListingFeatures::class)->normalizeWrite($validated, $property);
            $this->assertV2ListingCompleteness(array_merge($this->listingState($property), $validated));
            $wasPublished=$property->status==='published';$property->fill($this->listingPayload($validated,true));
            if ($financialEdit) $this->applyFinancialListingFields($request, $property);
            app(PropertySaiService::class)->detachInvalidDraftTerm($property);
            $cell=$this->regions->assertListingAllowed($user,(float)$property->latitude,(float)$property->longitude);$property->geo_cell_id=$cell?->id;
            $identity=array_merge(['purpose'=>$property->purpose,'type'=>$property->type,'latitude'=>$property->latitude,'longitude'=>$property->longitude,'area_m2'=>$property->area_m2,'bedrooms'=>$property->bedrooms,'bathrooms'=>$property->bathrooms,'address'=>$property->address],$validated);
            if ((int) $property->listing_input_version >= 6) $identity = array_merge($this->listingState($property), $validated);
            $asset=$this->identity->resolveOrCreateAsset($user,$identity,$property->propertyAsset);$property->property_asset_id=$asset->id;
            $property->status = 'draft';
            if ($property->review_status !== 'returned_for_correction') {
                $property->review_status = 'draft';
                $property->submitted_at = null;
                $property->reviewed_at = null;
                $property->last_review_reason = null;
            }
            if ($wasPublished) $property->published_at = null;
            $property->save();
            $this->syncLocation($property);
            if($replaceImages)$property->images()->delete();if($request->hasFile('images'))$this->storeImages($request,$property,$property->images()->count(),$storedPublic);$this->storeProofDocuments($request,$property,$user,$storedPrivate);app(\App\Services\ListingEditorDraftService::class)->attach($request,$property);
            $this->audit->record($user,$wasPublished?'listing.published_edit_moved_to_draft':'listing.updated',$property,['changed_fields'=>array_values(array_keys($validated)),'replace_images'=>$replaceImages,'property_asset_id'=>$asset->id],$request,$user->id);
            return $property->fresh(['images','documents','propertyAsset']);
        });}catch(Throwable $e){$this->deletePaths($storedPublic);$this->deletePrivatePaths($storedPrivate);throw $e;}
        if($replaceImages)$this->deleteImageFiles($oldImages);
        if ($request->boolean('submit_for_review')) {
            $property = $this->workflow->submit($user, $property, $request);
            return response()->json(['message'=>$property->status === 'published' ? 'تم نشر التعديلات.' : 'تم إرسال الإعلان للمراجعة.','data'=>$this->detailData($property,$request)]);
        }
        return response()->json(['message'=>'تم حفظ الإعلان كمسودة.','data'=>$this->detailData($property,$request)]);
    }

    public function destroy(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */$user=$request->user();$this->assertOwner($property,$user);
        abort_unless($property->ownerCanDelete(),409,'This listing cannot be deleted in its current review state.');
        [$images, $docs] = DB::transaction(function () use ($property, $user, $request): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $locked = Property::query()->lockForUpdate()->findOrFail($property->id);
            $this->assertOwner($locked, $user);
            abort_unless($locked->ownerCanDelete(),409,'This listing cannot be deleted in its current review state.');
            $images = PropertyImage::query()->where('property_id', $locked->id)->get();
            $docs = $locked->documents()->get();
            app(\App\Services\ListingVideoIntake::class)->retireProperty($locked);
            $this->identity->releaseRepresentationForListing($locked);
            $locked->delete();
            $this->audit->record($user,'listing.deleted',$locked,['property_asset_id'=>$locked->property_asset_id],$request,$user->id);
            return [$images, $docs];
        });
        $this->deleteImageFiles($images);$this->deleteProofFiles($docs);return response()->json(['message'=>'Listing deleted.']);
    }

    public function submit(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->assertOwner($property, $user);
        $property = $this->workflow->submit($user, $property, $request);
        $body = [
            'message' => $property->status === 'published' ? 'تم نشر الإعلان.' : 'تم إرسال الإعلان للمراجعة.',
            'data' => $this->detailData($property, $request),
        ];
        if ($request->boolean('upgrade_to_broker')) {
            $body['session'] = ['user' => $this->userData($user->fresh())];
        }
        return response()->json($body);
    }

    public function uploadProofDocuments(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->assertOwner($property, $user);
        abort_unless($property->ownerCanEdit(), 409, 'Proof documents cannot be changed in the current review state.');
        $request->validate([
            'proof_documents' => ['required', 'array', 'min:1', 'max:5'],
            'proof_documents.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ]);
        $paths = [];
        try {
            $property = DB::transaction(function () use ($request, $property, $user, &$paths): Property {
                User::query()->lockForUpdate()->findOrFail($user->id);
                $locked = Property::query()->lockForUpdate()->findOrFail($property->id);
                $this->assertOwner($locked, $user);
                abort_unless($locked->ownerCanEdit(), 409, 'Proof documents cannot be changed in the current review state.');
                if ($locked->documents()->count() + count($request->file('proof_documents', [])) > 5) {
                    throw ValidationException::withMessages(['proof_documents' => ['A listing may contain at most 5 proof documents.']]);
                }
                $this->storeProofDocuments($request, $locked, $user, $paths);
                $this->audit->record($user, 'listing.proof_documents_added', $locked, ['count' => count($paths)], $request, $user->id);
                return $locked->fresh(['images', 'documents', 'propertyAsset']);
            });
        } catch (Throwable $e) {
            $this->deletePrivatePaths($paths);
            throw $e;
        }
        return response()->json(['message' => 'Proof documents uploaded.', 'data' => $this->detailData($property, $request)]);
    }

    public function deleteProofDocument(Request $request, Property $property, ListingDocument $document): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->assertOwner($property, $user);
        abort_unless((int) $document->property_id === (int) $property->id, 404);
        abort_unless($property->ownerCanEdit(), 409, 'Proof documents cannot be changed in the current review state.');
        $path = DB::transaction(function () use ($request, $property, $document, $user): string {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $locked = Property::query()->lockForUpdate()->findOrFail($property->id);
            $this->assertOwner($locked, $user);
            abort_unless($locked->ownerCanEdit(), 409, 'Proof documents cannot be changed in the current review state.');
            $current = $locked->documents()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $path = $current->path;
            $current->delete();
            $this->audit->record($user, 'listing.proof_document_deleted', $locked, [], $request, $user->id);
            return $path;
        });
        $this->storage->deletePrivate($path);
        return response()->json(['message' => 'Proof document deleted.']);
    }

    public function media(Request $request, PropertyImage $image)
    {
        $sameImage = fn (Builder $photos) => $photos->whereKey($image->id);
        $publicProperty = app(\App\Services\PropertyDiscoveryFilterService::class)->publicQuery()
            ->whereHas('images', $sameImage)
            ->whereKey($image->property_id)->first(['id','updated_at']);

        if (! $publicProperty) {
            $user = $this->tokens->authenticate($request, false);
            abort_unless($user, 404);
            $property = $image->property()->whereHas('images', $sameImage)->firstOrFail();
            $isOwner = (int) $property->user_id === (int) $user->id;
            $isReviewer = $user->hasPermission('listings.moderate');
            abort_unless($isOwner || $isReviewer, 404);
        }
        abort_if($image->cdn_url, 404);
        $cacheable = $publicProperty !== null && !$request->headers->has('Authorization')
            && !$request->headers->has('Cookie') && !$request->user();
        $revision = $cacheable ? $publicProperty->updated_at?->toISOString() : null;
        return app(\App\Services\ListingImageService::class)->response($image->path,
            (string)$request->query('variant','detail'),$cacheable,$revision);
    }

    private function filterRules(): array
    {
        return app(\App\Services\PropertyDiscoveryFilterService::class)->rules();
    }

    private function prepareFinancialListingInput(Request $request, ?Property $existing): void
    {
        if ((int) $request->input('listing_input_version', $existing?->listing_input_version ?? 1) >= 6) {
            $purpose = (string) $request->input('purpose', $existing?->purpose ?? '');
            if ($purpose === 'rent') {
                $v = Validator::make(['monthly_rent' => $request->input('monthly_rent', $existing?->monthly_rent)], ['monthly_rent' => ['required', 'numeric', 'gt:0', 'max:9999999999999']])->validate();
                $request->merge(['monthly_rent' => $v['monthly_rent'], 'price' => round((float) $v['monthly_rent'], 2)]);
            }
            $request->merge(['price_display_mode' => 'excludes_sai']);
            return;
        }
        $purpose=(string)$request->input('purpose',$existing?->purpose??'');
        $hasRentFinance=$request->hasAny(['monthly_rent','rental_term_months','advance_months']);
        $rules=['price_display_mode'=>['nullable',Rule::in(['includes_sai','excludes_sai'])]];
        if($purpose==='rent' && $hasRentFinance){
            $rules += [
                'monthly_rent'=>['required','numeric','gt:0','max:9999999999999'],
                'rental_term_months'=>['required','integer','min:1','max:24'],
                'advance_months'=>['required','integer','min:1','max:24'],
            ];
        }
        $v=Validator::make($request->all(),$rules)->validate();
        if($purpose==='rent' && $hasRentFinance){
            $monthly=(float)($v['monthly_rent']??$existing?->monthly_rent??0);
            $term=(int)($v['rental_term_months']??$existing?->rental_term_months??0);
            $advance=(int)($v['advance_months']??$existing?->advance_months??0);
            if($advance>$term)throw ValidationException::withMessages(['advance_months'=>['عدد أشهر المقدم لا يمكن أن يتجاوز مدة التأجير.']]);
            $request->merge(['price'=>round($monthly*$advance,2)]);
        }
    }

    private function applyFinancialListingFields(Request $request, Property $property): void
    {
        if ((int) $property->listing_input_version >= 6) {
            $rent = $property->purpose === 'rent';
            $conditions = collect($property->rental_conditions ?? []);
            $monthly = $rent ? (float) $request->input('monthly_rent', $property->monthly_rent) : null;
            $property->forceFill(['monthly_rent' => $monthly,
                'rental_term_months' => $rent ? ($conditions->firstWhere('kind', 'duration')['months'] ?? null) : null,
                'advance_months' => $rent ? ($conditions->firstWhere('kind', 'advance')['months'] ?? null) : null,
                'price_display_mode' => 'excludes_sai']);
            if ($rent) $property->price = round($monthly, 2);
            return;
        }
        $purpose=(string)$property->purpose;
        // Special-condition text and price-display edits must not reinterpret
        // incomplete legacy rental amounts. Recalculate the legacy total only
        // for explicit amount input or an actual purpose change; never cast a
        // missing legacy duration/advance to zero merely because text changed.
        $hasRentFinance=$request->hasAny(['monthly_rent','rental_term_months','advance_months'])
            || ($property->monthly_rent!==null && ($request->has('price')
                || ($request->has('purpose') && (string)$property->getOriginal('purpose') !== $purpose)));
        if($purpose==='rent' && $hasRentFinance){
            $monthly=(float)$request->input('monthly_rent',$property->monthly_rent);
            $term=(int)$request->input('rental_term_months',$property->rental_term_months);
            $advance=(int)$request->input('advance_months',$property->advance_months);
            $property->forceFill(['monthly_rent'=>$monthly,'rental_term_months'=>$term,'advance_months'=>$advance,'price'=>round($monthly*$advance,2)]);
        }elseif($purpose!=='rent'){
            $property->forceFill(['monthly_rent'=>null,'rental_term_months'=>null,'advance_months'=>null]);
        }
        if($request->has('price_display_mode'))$property->price_display_mode=$request->input('price_display_mode');
    }

    private function listingRules(bool $partial): array
    {
        $required = $partial ? ['sometimes'] : ['required'];

        return [
            'title' => array_merge($required, ['string', 'max:160']),
            'description' => ['nullable', 'string', 'max:5000'],
            'purpose' => array_merge($required, [Rule::in(self::PURPOSES)]),
            'type' => array_merge($required, [Rule::in(self::TYPES)]),
            'tenure_type' => ['nullable', 'string', Rule::in(self::TENURE_TYPES)],
            'price' => array_merge($required, ['numeric', 'min:0', 'max:9999999999999']),
            'currency' => ['sometimes', 'string', 'regex:/^(?:[A-Za-z]{3}|YER_NEW)$/D'],
            'sai_policy_version' => ['sometimes', 'integer', 'in:2'],
            'listing_input_version' => ['nullable', 'integer', Rule::in([1, 2, 3, 4, 5, 6, 7, 8, 9])],
            'rental_conditions' => ['nullable'],
            'editor_draft_key' => ['nullable','uuid'],
            'editor_draft_revision' => ['required_with:editor_draft_key','integer','min:1'],
            'area_m2' => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'area_value' => ['nullable', 'numeric', 'gt:0', 'max:10000000'],
            'area_unit' => ['nullable', 'string', Rule::in(array_keys(self::AREA_UNITS))],
            'bedrooms' => ['nullable', 'integer', 'min:0', 'max:100'],
            'bathrooms' => ['nullable', 'integer', 'min:0', 'max:100'],
            'has_parking' => ['nullable', 'boolean'],
            'has_elevator' => ['nullable', 'boolean'], // accepted only for old clients, never exposed
            'floors_count' => ['nullable','integer','between:1,50'],
            'units_per_floor' => ['nullable'],
            'shop_openings' => ['nullable','integer','between:1,100'],
            'building_facade' => ['nullable', 'string', Rule::in(self::FACADES)],
            'address' => ['nullable', 'string', 'max:255'],
            'building_reference' => ['nullable', 'string', 'max:160'],
            'unit_number' => ['nullable', 'string', 'max:64'],
            'floor_number' => ['nullable', 'string', 'max:32'],
            'unit_occupies_entire_floor' => ['sometimes', 'boolean'],
            'land_boundary_geojson' => ['nullable'],
            'latitude' => array_merge($required, ['numeric', 'between:-90,90']),
            'longitude' => array_merge($required, ['numeric', 'between:-180,180']),
            'contact_phone' => ['nullable', 'string', 'max:32'],
            'contact_whatsapp' => ['nullable', 'string', 'max:32'],
            'ownership_document_type' => ['nullable', 'string', Rule::in(['purchase_deed','registry_record','partition_deed','court_judgment','inheritance_document','ownership_contract','other'])],
            'document_owner_name' => ['nullable', 'string', 'max:160'],
            'owner_relationship_type' => ['nullable', 'string', Rule::in(['owner','agent','heir','co_owner','other'])],
            'owner_relationship_note' => ['nullable', 'string', 'max:255'],
            'replace_images' => ['nullable', 'boolean'],
            'submit_for_review' => ['nullable', 'boolean'],
            'images' => ['nullable', 'array', 'max:12'],
            'images.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'proof_documents' => ['nullable', 'array', 'max:5'],
            'proof_documents.*' => ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'owner_id_front' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'owner_id_back' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'owner_selfie' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'ownership_proof' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ] + CategoryListingFeatures::listingRules();
    }

    private function listingPayload(array $validated, bool $partial): array
    {
        $allowed = [
            'sai_policy_version','listing_input_version', 'rental_conditions', 'title', 'description', 'purpose', 'type', 'tenure_type', 'price', 'currency',
            'floors_count', 'units_per_floor', 'shop_openings', 'area_m2', 'area_value', 'area_unit', 'bedrooms', 'bathrooms', 'has_parking', 'has_elevator', 'building_facade', 'address', 'latitude', 'longitude',
            'building_reference', 'unit_number', 'floor_number', 'unit_occupies_entire_floor', 'land_boundary_geojson',
            'contact_phone', 'contact_whatsapp',
            'ownership_document_type', 'document_owner_name', 'owner_relationship_type', 'owner_relationship_note',
            ...array_keys(CategoryListingFeatures::listingRules()),
        ];

        $payload = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $validated)) {
                $payload[$field] = $validated[$field];
            }
        }
        if (array_key_exists('currency', $payload)) {
            $payload['currency'] = strtoupper((string) $payload['currency']);
        } elseif (! $partial) {
            $payload['currency'] = 'YER';
        }

        if (($payload['type'] ?? null) === 'land') {
            $payload['bedrooms'] = null;
            $payload['bathrooms'] = null;
            $payload['building_reference'] = null;
            $payload['unit_number'] = null;
            $payload['floor_number'] = null;
        } elseif (! in_array(($payload['type'] ?? null), ['apartment','floor','office','shop'], true)) {
            $payload['building_reference'] = null;
            $payload['unit_number'] = null;
            $payload['floor_number'] = null;
            $payload['land_boundary_geojson'] = null;
        } else {
            $payload['land_boundary_geojson'] = null;
        }

        if (($payload['type'] ?? null) === 'floor') $payload['unit_number'] = null;
        return $payload;
    }

    private function normalizeListingFields(array $validated, ?Property $existing, bool $partial): array
    {
        $purpose = (string) ($validated['purpose'] ?? $existing?->purpose ?? '');
        $currency = strtoupper($validated['currency'] ?? $existing?->currency ?? 'YER');
        $modern = (int) ($validated['sai_policy_version'] ?? $existing?->sai_policy_version ?? 1) >= 2;
        if ($currency === 'YER_NEW' && (!$modern || $purpose !== 'sale')
            || ($modern && !in_array($currency, PropertySaiService::SALE_CURRENCIES, true) && $currency !== $existing?->currency)
            || ($modern && $purpose === 'rent' && $currency !== 'YER' && !($existing?->purpose === 'rent' && $currency === $existing?->currency))) {
            throw ValidationException::withMessages(['currency'=>['اختر عملة متاحة لنوع الإعلان.']]);
        }
        $type = (string) ($validated['type'] ?? $existing?->type ?? '');
        $version = (int) ($validated['listing_input_version'] ?? $existing?->listing_input_version ?? 1);
        if ($version >= 8) {
            $schema = app(\App\Services\DynamicPropertySchema::class);
            $storedFloor = (string) ($existing?->floor_number ?? '');
            $normalizedStoredFloor = $schema->normalizeFloor($storedFloor);
            $unchangedLegacyFloor = $partial && $existing?->exists === true
                && $existing->type === 'apartment' && $type === 'apartment'
                && $storedFloor !== '' && isset($validated['floor_number'])
                && $schema->normalizeFloor((string)$validated['floor_number']) === $normalizedStoredFloor
                && !in_array($normalizedStoredFloor, array_column($schema->definition()['apartment_floors'], 'value'), true);
            if ($unchangedLegacyFloor) {
                // The update route already authorized this exact listing. Keep
                // its stored identity, even when the current editor sends v9.
                $validated['floor_number'] = $storedFloor;
            } else {
                $checked = $schema->validateApartmentFloor($validated + ['type'=>$type]);
                if (isset($checked['floor_number'])) $validated['floor_number'] = $checked['floor_number'];
            }
        }
        // Every existing editor version needs its saved identity on a partial
        // edit; a missing type must not clear unit fields or downgrade to v1.
        if ($partial && $existing) {
            $state = $this->listingState($existing);
            foreach (['listing_input_version','type','building_reference','unit_number','floor_number','land_boundary_geojson'] as $key) {
                if (! array_key_exists($key, $validated)) $validated[$key] = $state[$key];
            }
        }
        // An optional position field must not erase a known historical unit.
        if ($version >= 7 && $purpose === 'rent' && $type === 'apartment'
            && $existing?->type === 'apartment' && trim((string) $existing?->unit_number) !== ''
            && trim((string) ($validated['unit_number'] ?? '')) === '') {
            $validated['unit_number'] = $existing->unit_number;
        }
        if (array_key_exists('rental_conditions', $validated)) {
            $conditions = app(\App\Services\RentalConditionService::class)->normalize($validated['rental_conditions'] ?? []);
            if ($purpose !== 'rent' && $conditions !== []) throw ValidationException::withMessages(['rental_conditions' => ['شروط الإيجار متاحة لإعلانات الإيجار فقط.']]);
            $validated['rental_conditions'] = $conditions;
        } elseif ($purpose !== 'rent') $validated['rental_conditions'] = [];
        if ($version >= 6 && ($type === 'floor' || ($type === 'apartment' && ($validated['unit_occupies_entire_floor'] ?? false)))
            && ! ($existing && ($existing->type === 'floor' || $existing->unit_occupies_entire_floor))) {
            throw ValidationException::withMessages(['unit_occupies_entire_floor' => ['حدد الشقة برقمها أو موضعها؛ نطاق الدور القديم محفوظ للإعلانات السابقة فقط.']]);
        }
        if ($version >= 6 && $purpose === 'rent' && $type === 'apartment' && array_key_exists('area_value', $validated) && $validated['area_value'] === null) {
            $validated['area_value'] = null; $validated['area_m2'] = null; $validated['area_unit'] = null;
            $withoutArea = true;
        } else $withoutArea = false;
        if ($version >= 8 && $type === 'shop' && isset($validated['area_unit']) && $validated['area_unit'] !== 'sqm') throw ValidationException::withMessages(['area_unit'=>['مساحة المحل بالمتر المربع.']]);
        $hasAreaInput = array_key_exists('area_value', $validated) || array_key_exists('area_unit', $validated);
        $hasLegacyArea = array_key_exists('area_m2', $validated);

        if ($hasAreaInput && ! $withoutArea) {
            $areaValue = array_key_exists('area_value', $validated)
                ? (float) $validated['area_value']
                : (float) ($existing?->area_value ?? $existing?->area_m2 ?? 0);
            $areaUnit = array_key_exists('area_unit', $validated)
                ? (string) $validated['area_unit']
                : (string) ($existing?->area_unit ?? 'sqm');

            if ($areaValue <= 0 || ! array_key_exists($areaUnit, self::AREA_UNITS)) {
                throw ValidationException::withMessages([
                    'area_value' => ['Area value and unit must be valid.'],
                ]);
            }

            $validated['area_value'] = round($areaValue, 2);
            $validated['area_unit'] = $areaUnit;
            $validated['area_m2'] = max(1, (int) round($areaValue * self::AREA_UNITS[$areaUnit]));
        } elseif ($hasLegacyArea && ! $withoutArea) {
            $validated['area_value'] = (float) $validated['area_m2'];
            $validated['area_unit'] = 'sqm';
        } elseif (! $partial && (($validated['listing_input_version'] ?? 1) === 2)) {
            throw ValidationException::withMessages([
                'area_value' => ['Area is required.'],
            ]);
        }

        $effectivePurpose = (string) ($validated['purpose'] ?? $existing?->purpose ?? '');
        $effectiveType = (string) ($validated['type'] ?? $existing?->type ?? '');
        if ($effectivePurpose !== 'sale' || ! in_array($effectiveType, self::SALE_TENURE_PROPERTY_TYPES, true)) {
            $validated['tenure_type'] = null;
        }

        if ($effectiveType === 'land') {
            $validated['bedrooms'] = null;
            $validated['bathrooms'] = null;
            $validated['has_parking'] = null;
            $validated['building_facade'] = $version >= 6 ? ($validated['building_facade'] ?? $existing?->building_facade) : null;
            $validated['building_reference'] = null;
            $validated['unit_number'] = null;
            $validated['floor_number'] = null;
        } elseif (! in_array($effectiveType, ['apartment','floor','office','shop'], true)) {
            $validated['building_reference'] = null;
            $validated['unit_number'] = null;
            $validated['floor_number'] = null;
            $validated['land_boundary_geojson'] = null;
        } else {
            $validated['land_boundary_geojson'] = null;
        }

        if ((int) ($validated['listing_input_version'] ?? 1) >= 4) {
            if (! in_array($effectiveType, self::RESIDENTIAL_TYPES, true)) {
                $validated['bedrooms'] = null; $validated['bathrooms'] = null;
            }
            if (! in_array($effectiveType, self::STRUCTURE_TYPES, true)) {
                $validated['has_parking'] = null;
                if (! ($version >= 6 && $effectiveType === 'land')) $validated['building_facade'] = null;
            }
        }
        $wholeFloor = $effectiveType === 'floor' || ($effectiveType === 'apartment' && (bool) ($validated['unit_occupies_entire_floor'] ?? $existing?->unit_occupies_entire_floor ?? false));
        if (! in_array($effectiveType, ['apartment', 'floor', 'building', 'office'], true)) $validated['has_elevator'] = null;
        $validated['unit_occupies_entire_floor'] = $effectiveType === 'apartment' && $wholeFloor;
        if ($wholeFloor) $validated['unit_number'] = null;
        if ($effectiveType === 'shop' && (int) ($validated['listing_input_version'] ?? 1) >= 4 && !array_key_exists('floor_number', $validated)) $validated['floor_number'] = null;
        if ($version >= 8) $validated = app(\App\Services\DynamicPropertySchema::class)->facts($validated + ['type'=>$type,'purpose'=>$purpose],true);
        if ($version >= 9) {
            $contacts=app(\App\Services\ListingContactService::class);
            foreach (['contact_phone','contact_whatsapp'] as $key) {
                if (array_key_exists($key,$validated) || !$partial) $validated[$key]=$contacts->normalize($validated[$key] ?? ($key==='contact_phone' ? ($existing?->user?->phone ?? request()->user()?->phone) : null),$key,$key==='contact_phone');
            }
            $checked = app(\App\Services\DynamicPropertySchema::class)->validateStructure($validated + ($existing ? $this->listingState($existing) : []));
            foreach (['floors_count','units_per_floor','shop_openings'] as $key) if (array_key_exists($key,$checked)) $validated[$key]=$checked[$key];
        }
        return $validated;
    }

    private function assertV2ListingCompleteness(array $listing): void
    {
        if ((int) ($listing['listing_input_version'] ?? 1) >= 8) {
            // A retained legacy floor is intrinsically the whole floor; the
            // current apartment-only flag must not require a fictional unit.
            if (($listing['type'] ?? '') === 'floor') $listing['unit_occupies_entire_floor'] = true;
            $errors=[];
            foreach (array_merge(['address','price'],app(\App\Services\DynamicPropertySchema::class)->required($listing)) as $key) {
                $value=$listing[$key] ?? null;
                if ($value === null || $value === '' || (in_array($key,['price','area_value','bedrooms','bathrooms'],true) && (float)$value <= 0)) $errors[$key][]='أكمل هذه المعلومة المطلوبة.';
            }
            if ($errors) throw ValidationException::withMessages($errors);
            return;
        }
        if (! in_array((int) ($listing['listing_input_version'] ?? 1), [2, 4, 5, 6, 7], true)) {
            return;
        }

        $errors = [];
        if (trim((string) ($listing['address'] ?? '')) === '') {
            $errors['address'][] = 'Address is required for listing input version 2.';
        }
        $optionalArea = (int) ($listing['listing_input_version'] ?? 1) >= 6 && ($listing['type'] ?? '') === 'apartment' && ($listing['purpose'] ?? '') === 'rent';
        if (! $optionalArea && (! isset($listing['area_value']) || (float) $listing['area_value'] <= 0 || empty($listing['area_unit']))) {
            $errors['area_value'][] = 'Area value and unit are required.';
        }
        if (! isset($listing['price']) || (float) $listing['price'] <= 0) {
            $errors['price'][] = 'Price must be greater than zero.';
        }

        $purpose = (string) ($listing['purpose'] ?? '');
        $type = (string) ($listing['type'] ?? '');
        if ($purpose === 'sale' && in_array($type, self::SALE_TENURE_PROPERTY_TYPES, true)) {
            if (! in_array((string) ($listing['tenure_type'] ?? ''), self::TENURE_TYPES, true)) {
                $errors['tenure_type'][] = 'حدد نوع الملكية: حر أو وقف.';
            }
        }

        if (in_array($type, self::RESIDENTIAL_TYPES, true)) {
            if (! isset($listing['bedrooms']) || (int) $listing['bedrooms'] < 1) {
                $errors['bedrooms'][] = 'Bedrooms are required for residential properties.';
            }
            if (! isset($listing['bathrooms']) || (int) $listing['bathrooms'] < 1) {
                $errors['bathrooms'][] = 'Bathrooms are required for residential properties.';
            }
        }
        if (in_array($type, self::STRUCTURE_TYPES, true)) {
            if (! array_key_exists('has_parking', $listing) || $listing['has_parking'] === null) {
                $errors['has_parking'][] = 'Parking availability must be selected.';
            }
            if (empty($listing['building_facade'])) {
                $errors['building_facade'][] = 'Building facade must be selected.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function listingState(Property $property): array
    {
        return [
            'listing_input_version' => $property->listing_input_version ?? 1,
            'title' => $property->title,
            'description' => $property->description,
            'rental_conditions' => $property->rental_conditions ?? [],
            'purpose' => $property->purpose,
            'type' => $property->type,
            'unit_occupies_entire_floor' => $property->type === 'floor' || (bool) $property->unit_occupies_entire_floor,
            'tenure_type' => $property->tenure_type,
            'price' => $property->price,
            'currency' => $property->currency,
            'area_m2' => $property->area_m2,
            'area_value' => $property->area_value ?? $property->area_m2,
            'area_unit' => $property->area_unit ?? 'sqm',
            'bedrooms' => $property->bedrooms,
            'bathrooms' => $property->bathrooms,
            'has_parking' => $property->has_parking,
            'has_elevator' => null,
            'floors_count' => $property->floors_count,
            'units_per_floor' => $property->units_per_floor,
            'shop_openings' => $property->shop_openings,
            'building_facade' => $property->building_facade,
            'address' => $property->address,
            'latitude' => $property->latitude,
            'longitude' => $property->longitude,
            'contact_phone' => $property->contact_phone,
            'contact_whatsapp' => $property->contact_whatsapp,
            'ownership_document_type' => $property->ownership_document_type,
            'document_owner_name' => $property->document_owner_name,
            'owner_relationship_type' => $property->owner_relationship_type,
            'owner_relationship_note' => $property->owner_relationship_note,
            'building_reference' => $property->building_reference,
            'unit_number' => $property->unit_number,
            'floor_number' => $property->floor_number,
            'land_boundary_geojson' => $property->land_boundary_geojson,
        ];
    }

    private function publicQuery(): Builder
    {
        return app(\App\Services\PropertyDiscoveryFilterService::class)->publicQuery()->with('images');
    }

    private function applyFilters(Builder $query, array $validated): void
    {
        app(\App\Services\PropertyDiscoveryFilterService::class)->apply($query, $validated);
    }

    private function validateBounds(array $validated): void
    {
        app(\App\Services\PropertyDiscoveryFilterService::class)->validateGeometry($validated);
    }

    private function applyBounds(Builder $query, array $validated): void
    {
        app(\App\Services\PropertyDiscoveryFilterService::class)->applyBounds($query, $validated);
    }

    private function assertOwner(Property $property, User $user): void
    {
        abort_unless((int) $property->user_id === (int) $user->id, 403);
    }

    private function syncLocation(Property $property): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(
            'UPDATE properties SET location = ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography WHERE id = ?',
            [(float) $property->longitude, (float) $property->latitude, $property->id],
        );
    }

    private function storeImages(
        Request $request,
        Property $property,
        int $offset,
        array &$storedPaths,
    ): void
    {
        $files = $request->file('images', []);
        $images = app(\App\Services\ListingImageService::class);
        $queues = app(\App\Services\BackgroundQueue::class);
        $cardFirst = $queues->enabled('images');
        foreach ($files as $index => $file) {
            $path = $images->store($file, 'listing-originals/' . $property->id, cardFirst: $cardFirst);
            if (! is_string($path) || $path === '') {
                throw new \RuntimeException('The uploaded image could not be stored.');
            }
            $storedPaths[] = $path;
            $image = $property->images()->create([
                'path' => $path,
                'cdn_url' => null,
                'sort_order' => $offset + $index,
                'is_primary' => ($offset + $index) === 0,
            ]);
            if ($cardFirst && ! $queues->submit('images', new \App\Jobs\PrepareListingImage($image->id, hash('sha256', $path)))) {
                $images->prepareVariants($path);
            }
        }
    }

    private function storeProofDocuments(Request $request, Property $property, User $user, array &$storedPaths): void
    {
        foreach ($request->file('proof_documents', []) as $file) {
            $path = $this->storage->storePrivate($file, 'listing_proofs/'.$property->id);
            if (! is_string($path) || $path === '') throw new \RuntimeException('Proof document could not be stored.');
            $storedPaths[] = $path;
            $property->documents()->create([
                'uploaded_by_user_id' => $user->id,
                'kind' => 'ownership_or_authorization',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'created_at' => now(),
            ]);
        }

        foreach ([
            'owner_id_front' => 'owner_id_front',
            'owner_id_back' => 'owner_id_back',
            'owner_selfie' => 'owner_selfie',
            'ownership_proof' => 'ownership_proof',
        ] as $field => $kind) {
            if (! $request->hasFile($field)) continue;
            $file = $request->file($field);
            if (! $file) continue;
            $path = $this->storage->storePrivate($file, 'listing_proofs/'.$property->id);
            if (! is_string($path) || $path === '') throw new \RuntimeException('Proof document could not be stored.');
            $storedPaths[] = $path;
            $old = $property->documents()->where('kind', $kind)->get();
            foreach ($old as $document) {
                $this->storage->deletePrivate($document->path);
                $document->delete();
            }
            $property->documents()->create([
                'uploaded_by_user_id' => $user->id,
                'kind' => $kind,
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'created_at' => now(),
            ]);
        }
    }

    private function assertAdvertiserCanCreateDraft(User $user): void
    {
        app(\App\Services\ContentModeration\CapabilityRestriction::class)->assertAllowed($user, 'publication');
        abort_unless($user->canCreateListings(), 403);
    }

    private function deleteProofFiles(iterable $documents): void { foreach($documents as $document){if($document->path)$this->storage->deletePrivate($document->path);} }
    private function deletePrivatePaths(array $paths): void { foreach($paths as $path)$this->storage->deletePrivate($path); }

    private function deleteImageFiles(iterable $images): void
    {
        foreach ($images as $image) {
            if (! $image->cdn_url && $image->path) {
                app(\App\Services\ListingImageService::class)->removeIfUnused($image->path);
            }
        }
    }

    private function deletePaths(array $paths): void
    {
        foreach ($paths as $path) {
            app(\App\Services\ListingImageService::class)->removeIfUnused($path);
        }
    }

    private function nearbyData(Property $property, Request $request): array
    {
        $image = $property->primaryImage;
        $imageUrl = $image ? $this->imageUrl($image, $request, 'card') : null;

        $data = [
            'id' => $property->id,
            'title' => $property->title,
            'purpose' => $property->purpose,
            'type' => $property->type,
            'price' => (float) $property->price,
            'currency' => $property->currency,
            'area_m2' => $property->area_m2,
            'bedrooms' => $property->bedrooms,
            'bathrooms' => $property->bathrooms,
            'address' => $property->address,
            'published_at' => $property->published_at?->toIso8601String(),
            'latitude' => (float) $property->latitude,
            'longitude' => (float) $property->longitude,
            'main_image' => $imageUrl,
            'image_urls' => $imageUrl ? [$imageUrl] : [],
            // Both nearby query paths select publicly visible properties before formatting.
            'is_spotlight' => $property->spotlight_until?->isFuture() === true,
        ];

        return array_intersect_key(
            app(\App\Services\DynamicPropertySchema::class)->facts($data, true),
            $data,
        );
    }

    private function mineWorkspaceData(Property $property, Request $request): array
    {
        $property->loadMissing(['images', 'documents']);
        return array_merge($this->summaryData($property, $request), [
            'description' => $property->description,
            'listing_input_version' => (int) ($property->listing_input_version ?? 1),
            'rental_conditions' => $property->rental_conditions ?? [],
            'contact_phone' => $property->contact_phone,
            'contact_whatsapp' => $property->contact_whatsapp,
            'review_status' => $property->review_status,
            'geo_cell_id' => $property->geo_cell_id,
            'property_asset_id' => $property->property_asset_id,
            'last_review_reason' => $property->last_review_reason,
            'proof_document_count' => $property->documents->count(),
            'can_submit' => $property->ownerCanEdit() && in_array($property->review_status, ['draft', 'returned_for_correction'], true),
            'can_edit' => $property->ownerCanEdit(),
            'can_delete' => $property->ownerCanDelete(),
            'is_owner' => true,
            'can_reduce_price' => app(PropertyPriceReductionService::class)->unavailableReason($property, $request->user()) === null,
            'status' => $property->status,
            'created_at' => $property->created_at?->toIso8601String(),
            'updated_at' => $property->updated_at?->toIso8601String(),
            'favorite_count' => (int) $property->favorite_count,
            'conversation_count' => (int) $property->conversation_count,
            'viewing_count' => (int) $property->viewing_count,
            'ownership_document_type' => $property->ownership_document_type,
            'document_owner_name' => $property->document_owner_name,
            'owner_relationship_type' => $property->owner_relationship_type,
            'owner_relationship_note' => $property->owner_relationship_note,
            'building_reference' => $property->building_reference,
            'unit_number' => $property->unit_number,
            'floor_number' => $property->floor_number,
            'land_boundary_geojson' => $property->land_boundary_geojson,
            'duplicate_check_status' => $property->duplicate_check_status,
            'duplicate_check_score' => (int) $property->duplicate_check_score,
            'duplicate_check_metadata' => $property->duplicate_check_metadata,
            'ownership_proof_present' => $property->documents->contains(
                fn (ListingDocument $document) => $document->kind === 'ownership_proof'
            ),
            'images' => $property->images
                ->map(fn (PropertyImage $image) => [
                    'id' => $image->id,
                    'url' => $this->imageUrl($image, $request),
                    'is_primary' => (bool) $image->is_primary,
                    'sort_order' => (int) $image->sort_order,
                    'variants' => $image->cdn_url ? [] : array_combine(array_keys(config('listing_media.variants')), array_map(fn($v)=>$this->imageUrl($image,$request,$v),array_keys(config('listing_media.variants')))),
                ])
                ->values(),
        ]);
    }

    private function detailData(Property $property, Request $request, ?bool $isOwner = null, bool $catalogOnly = false): array
    {
        $data = array_merge($this->summaryData($property, $request), [
            'description' => $property->description,
            'rental_conditions' => $property->rental_conditions ?? [],
            'images' => $property->images
                ->map(fn (PropertyImage $image) => [
                    'id' => $image->id,
                    'url' => $this->imageUrl($image, $request),
                    'is_primary' => (bool) $image->is_primary,
                    'sort_order' => (int) $image->sort_order,
                    'variants' => $image->cdn_url ? [] : array_combine(array_keys(config('listing_media.variants')), array_map(fn($v)=>$this->imageUrl($image,$request,$v),array_keys(config('listing_media.variants')))),
                ])
                ->values(),
        ]);

        if (! $catalogOnly) {
            $property->loadMissing('user.accountVerificationProfile.documents');
            $ratingQuery = AdvertiserRating::query()->publiclyVisible()->confirmedCustomerRatings()
                ->where('advertiser_user_id', $property->user_id);
            $ratingCount = (clone $ratingQuery)->count();
            $data['advertiser'] = array_merge([
                'id' => (int) $property->user_id,
                'name' => $this->advertiserDisplayName($property->user),
                'rating_average' => $ratingCount > 0 ? round((float) $ratingQuery->avg('rating'), 2) : 0.0,
                'rating_count' => $ratingCount,
            ], $this->advertiserVerificationData($property));
            $data['community'] = ['comments_count' => ListingComment::query()
                ->where('property_id', $property->id)->publiclyVisible()->count()];
        }

        if ($isOwner === null) {
            $viewer = $this->tokens->authenticate($request, false);
            $isOwner = $viewer !== null && (int) $viewer->id === (int) $property->user_id;
        }

        if ($isOwner) {
            $data['listing_input_version'] = (int) ($property->listing_input_version ?? 1);
            $data['contact_phone'] = $property->contact_phone;
            $data['contact_whatsapp'] = $property->contact_whatsapp;
            $data['review_status'] = $property->review_status;
            $data['geo_cell_id'] = $property->geo_cell_id;
            $data['property_asset_id'] = $property->property_asset_id;
            $data['last_review_reason'] = $property->last_review_reason;
            $data['proof_document_count'] = $property->documents()->count();
            $data['can_submit'] = $property->ownerCanEdit() && in_array($property->review_status, ['draft','returned_for_correction'], true);
            $data['can_edit'] = $property->ownerCanEdit();
            $data['can_delete'] = $property->ownerCanDelete();
            $data['can_reduce_price'] = app(PropertyPriceReductionService::class)->unavailableReason($property, $request->user()) === null;
            $data['ownership_document_type'] = $property->ownership_document_type;
            $data['document_owner_name'] = $property->document_owner_name;
            $data['owner_relationship_type'] = $property->owner_relationship_type;
            $data['owner_relationship_note'] = $property->owner_relationship_note;
            $data['building_reference'] = $property->building_reference;
            $data['unit_number'] = $property->unit_number;
            $data['floor_number'] = $property->floor_number;
            $data['land_boundary_geojson'] = $property->land_boundary_geojson;
            $data['duplicate_check_status'] = $property->duplicate_check_status;
            $data['duplicate_check_score'] = (int) $property->duplicate_check_score;
            $data['duplicate_check_metadata'] = $property->duplicate_check_metadata;
            $data['ownership_proof_present'] = $property->documents()->where('kind', 'ownership_proof')->exists();
        }
        $data = array_intersect_key(app(\App\Services\DynamicPropertySchema::class)->facts($data,true),$data);
        if (config('listing_video.playback')) {
            $video = app(\App\Services\ListingVideoIntake::class)->forProperty($property->id);
            if ($video && $video->state === 'ready' && $video->actor_id === (int) $property->user_id
                && ($isOwner || $video->publiclyPlayable($property))) {
                $data['video'] = $video->playbackData();
            }
        }
        return $data;
    }

    private function advertiserDisplayName(?User $user): string
    {
        if (! $user) return 'Advertiser';
        return app(BrokerRankingService::class)->publicIdentity($user)['name'];
    }

    private function advertiserVerificationData(Property $property): array
    {
        $profile = $property->user?->accountVerificationProfile;
        if ($profile?->type === 'owner') $profile = null;
        $identity = $property->user ? app(BrokerRankingService::class)->publicIdentity($property->user) : null;
        if (! $identity || ! $identity['verified']) {
            $type = $identity['account_type'] ?? 'individual';
            return [
                'verification_type' => null,
                'verification_label' => match ($type) { 'office' => 'مكتب عقاري', 'broker' => 'دلال', default => 'معلن' },
                'verification_status' => $profile?->isApproved() ? 'not_submitted' : ($profile?->status ?? 'not_submitted'),
                'verification_flags' => [
                    'identity_reviewed' => false,
                    'relationship_document_reviewed' => false,
                    'professional_document_reviewed' => false,
                    'commercial_register_reviewed' => false,
                    'office_documents_reviewed' => false,
                    'office_location_registered' => false,
                ],
            ];
        }

        $kinds = $profile->documents->pluck('kind');
        $details = $profile->details ?? [];
        $professional = $profile->type === 'broker' && $kinds->contains('professional_license');
        $label = match ($profile->type) {
            'broker' => $professional ? 'دلال مهني' : 'دلال',
            'office' => 'مكتب عقاري',
            default => 'معلن',
        };
        return [
            'verification_type' => $profile->type,
            'verification_label' => $label,
            'verification_status' => $profile->status,
            'verification_flags' => [
                'identity_reviewed' => true,
                'relationship_document_reviewed' => false,
                'professional_document_reviewed' => $professional,
                'commercial_register_reviewed' => $profile->type === 'office' && $kinds->contains('commercial_register'),
                'office_documents_reviewed' => $profile->type === 'office' && $kinds->contains('office_license'),
                'office_location_registered' => $profile->type === 'office' && isset($details['latitude'], $details['longitude']),
            ],
        ];
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371.0088;
        $latDelta = deg2rad($lat2 - $lat1);
        $lngDelta = deg2rad($lng2 - $lng1);

        $a = sin($latDelta / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lngDelta / 2) ** 2;

        $a = max(0.0, min(1.0, $a));

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
