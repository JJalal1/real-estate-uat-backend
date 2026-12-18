<?php

namespace Tests\Feature;

use App\Models\Governorate;
use App\Models\Property;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\PropertyGovernorates;
use App\Services\SanaaRegion;
use App\Services\SupportTeamRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PropertyGovernoratesTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanaa_boundaries_and_historical_links_resolve_to_one_governorate(): void
    {
        $sanaa = $this->governorate(SanaaRegion::CODE);
        $legacy = $this->governorate(SanaaRegion::LEGACY_CODE, false);
        $dhamar = $this->governorate('DHAMAR');
        $ibb = $this->governorate('IBB');
        $owner = User::factory()->create();
        $dhamarCell = $this->cell($dhamar, 'test-dhamar', 14.5);
        $oldCell = $this->cell($legacy, 'test-old-sanaa', 15.0);
        $city = $this->listing($owner, 15.3694, 44.191);
        $province = $this->listing($owner, 15.46, 44.36);
        $cityWithStaleLink = $this->listing($owner, 15.3694, 44.191, $dhamarCell);
        $legacyCellListing = $this->listing($owner, 0, 0, $oldCell);
        $legacyReviewedListing = $this->listing($owner, 0, 0);
        $this->review($legacyReviewedListing, $legacy);
        $outside = $this->listing($owner, 14.545, 44.4, $dhamarCell);
        $this->review($outside, $ibb);
        $reviewOnly = $this->listing($owner, 14.545, 44.4);
        $this->review($reviewOnly, $dhamar);
        $outsideWithOldCell = $this->listing($owner, 14.545, 44.4, $oldCell);
        $this->review($outsideWithOldCell, $dhamar);
        $outsideWithStaleReview = $this->listing($owner, 14.545, 44.4);
        $this->review($outsideWithStaleReview, $sanaa);
        $unknown = $this->listing($owner, 0, 0);
        $this->review($unknown, $sanaa, 'payment_review');

        $service = app(PropertyGovernorates::class);
        $expected = [
            $city->id => $sanaa,
            $province->id => $sanaa,
            $cityWithStaleLink->id => $sanaa,
            $legacyCellListing->id => $sanaa,
            $legacyReviewedListing->id => $sanaa,
            $outside->id => $dhamar,
            $reviewOnly->id => $dhamar,
            $outsideWithOldCell->id => $dhamar,
            $outsideWithStaleReview->id => null,
            $unknown->id => null,
        ];
        $rows = $service->query()->whereIn('properties.id', array_keys($expected))->orderBy('properties.id')->get();
        $this->assertCount(count($expected), $rows);
        $this->assertSame($expected, $rows->mapWithKeys(fn ($row) => [
            (int) $row->id => $row->governorate_id === null ? null : (int) $row->governorate_id,
        ])->all());
        $sanaaListings = array_slice(array_keys($expected), 0, 5);
        foreach ([[$legacy], [$sanaa], [$legacy, $sanaa]] as $filter) {
            $this->assertSame($sanaaListings, $service->ids($filter)
                ->orderBy('property_region.id')->pluck('id')->map(fn ($id) => (int) $id)->all());
        }
        $this->assertSame($sanaa, $service->canonicalId($legacy));
        $this->assertSame($dhamar, $service->canonicalId($dhamar));
        $this->assertNull($service->canonicalId(null));
        $this->assertSame($sanaa, app(SupportTeamRoutingService::class)->listingGovernorateId($legacyCellListing));
    }

    private function governorate(string $code, bool $active = true): int
    {
        return Governorate::query()->updateOrCreate(['code' => $code], ['name_ar' => $code, 'is_active' => $active])->id;
    }

    private function cell(int $province, string $code, float $latitude): int
    {
        $top = $latitude + 0.01;
        $boundary = json_encode(['type' => 'Polygon', 'coordinates' => [[[44.4, $latitude], [44.41, $latitude],
            [44.41, $top], [44.4, $top], [44.4, $latitude]]]], JSON_THROW_ON_ERROR);
        $cell = ['governorate_id' => $province, 'code' => $code, 'name_ar' => $code, 'boundary_json' => $boundary];
        if (DB::getDriverName() === 'pgsql') {
            $cell['boundary'] = DB::raw("ST_SetSRID(ST_MakeEnvelope(44.4, {$latitude}, 44.41, {$top}), 4326)");
        }

        return DB::table('geo_cells')->insertGetId($cell);
    }

    private function listing(User $owner, float $latitude, float $longitude, ?int $cell = null): Property
    {
        return Property::query()->create([
            'user_id' => $owner->id, 'title' => 'عقار تجريبي', 'type' => 'house',
            'purpose' => 'sale', 'price' => 10000, 'currency' => 'YER', 'status' => 'published',
            'latitude' => $latitude, 'longitude' => $longitude, 'geo_cell_id' => $cell,
        ]);
    }

    private function review(Property $property, int $province, string $type = 'listing_review'): void
    {
        SupportTask::query()->create([
            'source_type' => $type, 'source_id' => $property->id, 'subject' => $property->title,
            'status' => 'completed', 'governorate_id' => $province,
        ]);
    }
}
