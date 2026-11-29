<?php

namespace App\Services;

use App\Models\Property;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class PropertyGovernorates
{
    private const SANAA_CODES = [SanaaRegion::CODE, SanaaRegion::LEGACY_CODE];

    public function __construct(private readonly YemenGovernorateCatalog $catalog) {}

    /** One row per listing, with the active governorate ID when known. */
    public function query(): Builder
    {
        $sanaaCoordinates = Property::withoutGlobalScopes()->select('properties.id')
            ->whereBetween('properties.latitude', [-90, 90])
            ->whereBetween('properties.longitude', [-180, 180]);
        $this->catalog->apply($sanaaCoordinates, SanaaRegion::CODE);

        return DB::table('properties')
            ->leftJoinSub($sanaaCoordinates, 'sanaa_coordinates', 'sanaa_coordinates.id', '=', 'properties.id')
            ->leftJoin('governorates as sanaa', fn ($join) => $join
                ->where('sanaa.code', SanaaRegion::CODE)->where('sanaa.is_active', true))
            ->leftJoin('geo_cells as cell', 'cell.id', '=', 'properties.geo_cell_id')
            ->leftJoin('governorates as cell_region', 'cell_region.id', '=', 'cell.governorate_id')
            ->leftJoin('support_tasks as review', fn ($join) => $join
                ->on('review.source_id', '=', 'properties.id')->where('review.source_type', 'listing_review'))
            ->leftJoin('governorates as review_region', 'review_region.id', '=', 'review.governorate_id')
            ->select('properties.id')
            ->selectRaw('CASE
                WHEN sanaa_coordinates.id IS NOT NULL AND sanaa.id IS NOT NULL THEN sanaa.id
                WHEN sanaa.id IS NOT NULL
                    AND (properties.latitude IS NULL OR properties.longitude IS NULL
                        OR properties.latitude NOT BETWEEN -90 AND 90 OR properties.longitude NOT BETWEEN -180 AND 180
                        OR (properties.latitude = 0 AND properties.longitude = 0))
                    AND (cell_region.code IN (?, ?) OR review_region.code IN (?, ?)) THEN sanaa.id
                WHEN cell_region.is_active AND cell_region.code NOT IN (?, ?) THEN cell_region.id
                WHEN review_region.is_active AND review_region.code NOT IN (?, ?) THEN review_region.id
                ELSE NULL END AS governorate_id', [...self::SANAA_CODES, ...self::SANAA_CODES, ...self::SANAA_CODES, ...self::SANAA_CODES]);
    }

    public function ids(array $governorateIds): Builder
    {
        $aliases = $this->sanaaAliases();
        $ids = array_map(fn (int $id) => $aliases[$id] ?? $id, $governorateIds);

        return DB::query()->fromSub($this->query(), 'property_region')
            ->whereIn('property_region.governorate_id', array_unique($ids))->select('property_region.id');
    }

    public function canonicalId(?int $id): ?int
    {
        return $id === null ? null : ($this->sanaaAliases()[$id] ?? $id);
    }

    private function sanaaAliases(): array
    {
        $regions = DB::table('governorates')->whereIn('code', self::SANAA_CODES)
            ->get(['id', 'code', 'is_active'])->keyBy('code');
        $legacy = $regions->get(SanaaRegion::LEGACY_CODE);
        $sanaa = $regions->get(SanaaRegion::CODE);

        return $legacy && $sanaa?->is_active ? [(int) $legacy->id => (int) $sanaa->id] : [];
    }
}
