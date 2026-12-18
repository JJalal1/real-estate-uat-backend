<?php

namespace Tests\Feature;

use App\Models\SavedPropertySearch;
use App\Models\Property;
use App\Models\User;
use App\Services\SavedPropertySearchService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SavedSearchPersistenceIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_filter_collision_is_a_validation_error_and_preserves_both_saved_searches(): void
    {
        [$user, $headers] = $this->actor(1);
        $first = $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Original land', 'filters' => ['type' => 'land'], 'alert_frequency' => 'off',
        ])->assertCreated()->json('data.id');
        $second = $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Original villa', 'filters' => ['type' => 'villa'],
        ])->assertCreated()->json('data.id');
        $before = SavedPropertySearch::where('user_id', $user->id)->orderBy('id')->get()->toArray();

        $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$second, [
            'name' => 'Must not partially persist', 'filters' => ['type' => 'land'], 'alert_frequency' => 'off',
        ])->assertUnprocessable()->assertJsonValidationErrors('filters');

        $this->assertSame($before, SavedPropertySearch::where('user_id', $user->id)->orderBy('id')->get()->toArray());
        $this->withHeaders($headers)->getJson('/api/saved-searches')->assertOk()->assertJsonCount(2, 'data');
        $this->assertNotSame($first, $second);
    }

    public function test_a_canonical_empty_search_cannot_subscribe_to_every_property(): void
    {
        [, $headers] = $this->actor(2);
        $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Whitespace is not a search criterion', 'filters' => ['search' => '   '],
        ])->assertUnprocessable()->assertJsonValidationErrors('filters');
        $this->assertDatabaseCount('saved_property_searches', 0);
    }

    public function test_actor_deactivation_after_middleware_prevents_a_new_persistent_search(): void
    {
        [$user, $headers] = $this->actor(3);
        $route = app('router')->getRoutes()->match(Request::create('/api/saved-searches', 'POST'));
        $route->middleware(DeactivateSavedSearchActor::class);
        $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Must not survive account deactivation', 'filters' => ['type' => 'land'],
        ])->assertForbidden();
        $this->assertDatabaseCount('saved_property_searches', 0);
        $this->assertSame(User::STATUS_SUSPENDED, $user->fresh()->account_status);
    }

    public function test_duplicate_create_preserves_the_existing_explicit_alert_configuration(): void
    {
        [$user, $headers] = $this->actor(4);
        $first = $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Existing private name', 'filters' => ['type' => 'land'], 'alert_frequency' => 'off',
        ])->assertCreated()->json('data.id');
        $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Different requested name', 'filters' => ['type' => 'land'], 'alert_frequency' => 'instant',
        ])->assertOk()->assertJsonPath('data.id', $first)
            ->assertJsonPath('data.name', 'Existing private name')->assertJsonPath('data.alert_frequency', 'off');
        $this->assertSame(1, SavedPropertySearch::where('user_id', $user->id)->count());
    }

    public function test_identical_filters_are_account_scoped_and_foreign_edits_remain_rejected(): void
    {
        [, $firstHeaders] = $this->actor(5);
        [, $secondHeaders] = $this->actor(6);
        $one = $this->withHeaders($firstHeaders)->postJson('/api/saved-searches', [
            'name' => 'First account', 'filters' => ['type' => 'land'],
        ])->assertCreated()->json('data.id');
        $two = $this->withHeaders($secondHeaders)->postJson('/api/saved-searches', [
            'name' => 'Second account', 'filters' => ['type' => 'land'],
        ])->assertCreated()->json('data.id');
        $this->assertNotSame($one, $two);
        $this->withHeaders($secondHeaders)->patchJson('/api/saved-searches/'.$one, ['name' => 'Foreign edit'])->assertNotFound();
        $this->withHeaders($secondHeaders)->deleteJson('/api/saved-searches/'.$one)->assertNotFound();
        $this->assertDatabaseHas('saved_property_searches', ['id' => $one, 'name' => 'First account']);
        $this->assertDatabaseCount('saved_property_searches', 2);
    }

    public function test_category_enums_survive_create_read_and_name_only_patch_without_colliding(): void
    {
        [$owner, $headers] = $this->actor(7);
        $cases = [
            ['type' => 'land', 'land_use' => 'residential'],
            ['type' => 'land', 'land_use' => 'commercial'],
            ['type' => 'farm', 'farm_water_source' => 'well', 'farm_crop_type' => 'fruit'],
            ['type' => 'farm', 'farm_water_source' => 'rain', 'farm_crop_type' => 'grains'],
        ];

        foreach ($cases as $index => $filters) {
            $match = $this->listing($owner, $filters);
            $this->listing($owner, $filters + ['status' => 'draft', 'review_status' => 'draft']);
            $expected = $filters;
            ksort($expected);
            $created = $this->withHeaders($headers)->postJson('/api/saved-searches', [
                'name' => 'Synthetic category '.$index, 'filters' => $filters, 'alert_frequency' => 'off',
            ])->assertCreated()->assertJsonPath('data.filters', $expected)->assertJsonPath('data.matching_count', 1);
            $id = $created->json('data.id');
            $stored = SavedPropertySearch::findOrFail($id);
            $this->assertSame($expected, $stored->filters);
            $this->assertSame([$match->id], app(SavedPropertySearchService::class)->queryFor($stored->filters)->pluck('id')->all());
            $fingerprint = $stored->fingerprint;

            $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$id, ['name' => 'Renamed '.$index])
                ->assertOk()->assertJsonPath('data.filters', $expected)->assertJsonPath('data.alert_frequency', 'off');
            $this->assertSame($fingerprint, $stored->fresh()->fingerprint);
            $this->withHeaders($headers)->postJson('/api/saved-searches', [
                'name' => 'Duplicate name ignored', 'filters' => array_reverse($filters, true),
            ])->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.alert_frequency', 'off');

            $rows = $this->withHeaders($headers)->getJson('/api/saved-searches')->assertOk()->json('data');
            $restored = collect($rows)->firstWhere('id', $id);
            $this->assertSame($expected, $restored['filters']);
        }

        $this->assertDatabaseCount('saved_property_searches', 4);
        $this->assertSame(4, SavedPropertySearch::query()->distinct()->count('fingerprint'));
    }

    public function test_false_and_integer_category_filters_keep_their_types_and_multi_type_matches(): void
    {
        [$owner, $headers] = $this->actor(8);
        $office = $this->listing($owner, ['type' => 'office', 'section_elevator' => false, 'parking_spaces' => 2]);
        $apartment = $this->listing($owner, ['type' => 'apartment', 'has_elevator' => false, 'parking_spaces' => 3]);
        $this->listing($owner, ['type' => 'office', 'section_elevator' => true, 'parking_spaces' => 2]);
        $this->listing($owner, ['type' => 'office', 'parking_spaces' => 2]); // Availability is unknown.
        $filters = ['types' => ['office', 'apartment'], 'purpose' => 'sale',
            'has_section_elevator' => false, 'min_parking_spaces' => '2', 'min_price' => '0', 'max_price' => '50000000'];
        $created = $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Synthetic false availability', 'filters' => $filters, 'alert_frequency' => 'off',
        ])->assertCreated()->assertJsonPath('data.filters.types', ['apartment', 'office'])
            ->assertJsonPath('data.filters.has_section_elevator', false)
            ->assertJsonPath('data.filters.min_parking_spaces', 2)->assertJsonPath('data.matching_count', 2);
        $row = SavedPropertySearch::findOrFail($created->json('data.id'));
        $this->assertFalse($row->filters['has_section_elevator']);
        $this->assertIsInt($row->filters['min_parking_spaces']);
        $this->assertSame([$office->id, $apartment->id], app(SavedPropertySearchService::class)
            ->queryFor($row->filters)->orderBy('id')->pluck('id')->all());
        $filters['types'] = ['apartment', 'office'];
        $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Reordered duplicate', 'filters' => $filters,
        ])->assertOk()->assertJsonPath('data.id', $row->id);
        $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$row->id, ['is_active' => false])
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.filters.has_section_elevator', false);
    }

    public function test_category_patch_collision_and_invalid_filters_are_atomic(): void
    {
        [$owner, $headers] = $this->actor(9);
        foreach (['residential', 'commercial'] as $use) {
            $this->withHeaders($headers)->postJson('/api/saved-searches', [
                'name' => $use, 'filters' => ['type' => 'land', 'land_use' => $use], 'alert_frequency' => 'off',
            ])->assertCreated();
        }
        $second = SavedPropertySearch::query()->where('user_id', $owner->id)->latest('id')->firstOrFail();
        $before = SavedPropertySearch::query()->orderBy('id')->get()->toArray();
        $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$second->id, [
            'name' => 'Must not persist', 'filters' => ['type' => 'land', 'land_use' => 'residential'],
        ])->assertUnprocessable()->assertJsonValidationErrors('filters');
        foreach ([['type' => 'land', 'land_use' => 'unknown'], ['type' => 'farm', 'farm_water_source' => 0],
            ['type' => 'farm', 'farm_crop_type' => 'unknown'], ['type' => 'office', 'has_section_elevator' => 'false'],
            ['type' => 'office', 'min_office_rooms' => 0], ['min_price' => 2, 'max_price' => 1]] as $filters) {
            $this->withHeaders($headers)->postJson('/api/saved-searches', ['name' => 'Rejected', 'filters' => $filters])
                ->assertUnprocessable();
            $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$second->id, [
                'name' => 'Must not partially change', 'filters' => $filters,
            ])->assertUnprocessable();
        }
        $this->assertSame($before, SavedPropertySearch::query()->orderBy('id')->get()->toArray());
    }

    public function test_category_searches_remain_account_scoped_and_inapplicable_fields_are_removed(): void
    {
        [, $firstHeaders] = $this->actor(10);
        [, $secondHeaders] = $this->actor(11);
        $filters = ['type' => 'farm', 'farm_water_source' => 'well', 'farm_crop_type' => 'fruit', 'land_use' => 'commercial'];
        $first = $this->withHeaders($firstHeaders)->postJson('/api/saved-searches', [
            'name' => 'First private farm search', 'filters' => $filters, 'alert_frequency' => 'off',
        ])->assertCreated()->assertJsonMissingPath('data.filters.land_use')->json('data.id');
        $this->withHeaders($secondHeaders)->getJson('/api/saved-searches')->assertOk()->assertJsonCount(0, 'data');
        $second = $this->withHeaders($secondHeaders)->postJson('/api/saved-searches', [
            'name' => 'Second private farm search', 'filters' => $filters, 'alert_frequency' => 'off',
        ])->assertCreated()->json('data.id');
        $this->assertNotSame($first, $second);
        $this->withHeaders($secondHeaders)->patchJson('/api/saved-searches/'.$first, [
            'filters' => ['type' => 'farm', 'farm_water_source' => 'rain'],
        ])->assertNotFound();
        $this->withHeaders($secondHeaders)->deleteJson('/api/saved-searches/'.$first)->assertNotFound();
        $this->assertSame('well', SavedPropertySearch::findOrFail($first)->filters['farm_water_source']);
    }

    public function test_corrected_wire_types_reuse_a_preexisting_numeric_category_fingerprint(): void
    {
        [$owner, $headers] = $this->actor(12);
        $legacy = ['type' => 'office', 'purpose' => 'sale', 'min_office_rooms' => 3.0, 'has_section_elevator' => 0.0];
        ksort($legacy);
        $row = SavedPropertySearch::query()->create([
            'user_id' => $owner->id, 'name' => 'Existing numeric representation', 'filters' => $legacy,
            'fingerprint' => hash('sha256', json_encode($legacy, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)),
            'alert_frequency' => 'off', 'is_active' => true, 'last_checked_at' => now(),
        ]);
        $corrected = ['type' => 'office', 'purpose' => 'sale', 'min_office_rooms' => 3, 'has_section_elevator' => false];
        $this->assertSame($row->fingerprint, app(SavedPropertySearchService::class)->fingerprint($corrected));
        $this->withHeaders($headers)->postJson('/api/saved-searches', [
            'name' => 'Duplicate after upgrade', 'filters' => $corrected, 'alert_frequency' => 'instant',
        ])->assertOk()->assertJsonPath('data.id', $row->id)->assertJsonPath('data.name', 'Existing numeric representation')
            ->assertJsonPath('data.alert_frequency', 'off');
        $this->withHeaders($headers)->patchJson('/api/saved-searches/'.$row->id, ['filters' => $corrected])
            ->assertOk()->assertJsonPath('data.filters.has_section_elevator', false)->assertJsonPath('data.filters.min_office_rooms', 3);
        $this->assertSame($row->fingerprint, $row->fresh()->fingerprint);
        $this->assertDatabaseCount('saved_property_searches', 1);
    }

    private function listing(User $owner, array $changes): Property
    {
        return Property::query()->create($changes + [
            'user_id' => $owner->id, 'title' => 'عقار اصطناعي لقبول البحث', 'purpose' => 'sale', 'type' => 'land',
            'price' => 50000000, 'currency' => 'YER', 'address' => 'صنعاء', 'latitude' => 15.3694, 'longitude' => 44.1910,
            'status' => 'published', 'review_status' => 'approved', 'availability_status' => 'available', 'published_at' => now(),
        ]);
    }

    private function actor(int $number): array
    {
        $user = User::create(['name' => 'Synthetic search account '.$number,
            'email' => 'search-integrity-'.$number.'@example.invalid',
            'phone' => '+120255502'.str_pad((string) $number, 2, '0', STR_PAD_LEFT),
            'phone_verified_at' => now(), 'account_status' => User::STATUS_ACTIVE,
            'password' => 'synthetic-test-password']);
        $plain = 'synthetic-search-integrity-'.hash('sha256', (string) $number);
        $user->apiTokens()->create(['name' => 'disposable-only', 'token_hash' => hash('sha256', $plain),
            'token_prefix' => substr($plain, 0, 12), 'expires_at' => now()->addHour()]);
        return [$user, ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json']];
    }
}

/** Reproduce an account changing after the HTTP active-account gate passed. */
class DeactivateSavedSearchActor
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->user()->forceFill(['account_status' => User::STATUS_SUSPENDED])->save();
        return $next($request);
    }
}
