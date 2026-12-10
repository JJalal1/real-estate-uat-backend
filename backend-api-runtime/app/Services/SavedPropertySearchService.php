<?php

namespace App\Services;

use App\Models\Property;
use App\Models\SavedPropertySearch;
use Illuminate\Database\Eloquent\Builder;

class SavedPropertySearchService
{
    public const ALERT_FREQUENCIES = ['instant', 'daily', 'off'];
    public const PURPOSES = ['sale', 'rent'];
    public const TYPES = ['apartment', 'floor', 'building', 'house', 'villa', 'land', 'shop', 'office', 'farm'];

    public function normalizeFilters(array $filters): array
    {
        $filters = SanaaRegion::fields($filters);
        $rules = app(PropertyDiscoveryFilterService::class)->rules();
        $normalized = [];
        foreach ($rules as $key => $constraints) {
            if (! array_key_exists($key, $filters) || $filters[$key] === null || $filters[$key] === '') {
                continue;
            }
            // The shared discovery rules own the wire types. A new category
            // enum must not silently fall through to a numeric conversion.
            $normalized[$key] = match (true) {
                in_array('array', $constraints, true) => array_values($filters[$key]),
                in_array('boolean', $constraints, true) => (bool) $filters[$key],
                in_array('integer', $constraints, true) => (int) $filters[$key],
                in_array('numeric', $constraints, true) => (float) $filters[$key],
                default => trim((string) $filters[$key]),
            };
        }
        $normalized=app(DynamicPropertySchema::class)->filters($normalized);
        ksort($normalized);
        return $normalized;
    }

    public function fingerprint(array $filters): string
    {
        $canonical = $this->normalizeFilters($filters);
        // Previously saved category booleans and counts were hashed as floats.
        // Keep that internal representation for recoverable numeric criteria
        // so corrected wire types do not create a duplicate saved search. Enum
        // strings must retain their meaning; a historical zero cannot identify
        // which land use, water source or crop the user originally requested.
        foreach (CategoryListingFeatures::filterRules() as $key => $constraints) {
            if (array_key_exists($key, $canonical) &&
                (in_array('boolean', $constraints, true) || in_array('integer', $constraints, true))) {
                $canonical[$key] = (float) $canonical[$key];
            }
        }
        return hash('sha256', json_encode(
            $canonical,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    public function queryFor(array $filters): Builder
    {
        $filters = $this->normalizeFilters($filters);
        $query = app(PropertyDiscoveryFilterService::class)->publicQuery();
        $discovery = app(PropertyDiscoveryFilterService::class);
        $discovery->apply($query, $filters);
        $discovery->applyGeometry($query, $filters);

        return $query;
    }

    public function latestMatchId(array $filters): ?int
    {
        $id = $this->queryFor($filters)->max('id');
        return $id === null ? null : (int) $id;
    }

    public function matchingCount(array $filters): int
    {
        return $this->queryFor($filters)->count();
    }

    /** @return list<Property> */
    public function newMatches(SavedPropertySearch $search, int $limit = 10): array
    {
        $query = $this->queryFor($search->filters ?? [])->orderBy('id');
        if ($search->last_match_property_id !== null) {
            $query->where('id', '>', $search->last_match_property_id);
        }
        return $query->limit($limit)->get()->all();
    }
}
