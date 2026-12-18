<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\FinancialPropertyController;
use App\Http\Controllers\Api\PropertyController;
use App\Models\AccountVerificationProfile;
use App\Models\ListingEditorDraft;
use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\User;
use App\Services\PropertyIdentityService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** C01/C05 exercise routed responses and authorized account checkpoints. */
class DohaListingContractsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_reads_keep_the_explicit_rent_basis_and_input_version_on_both_routes(): void
    {
        [$owner, $headers] = $this->actor('owner-projection');
        $this->assertInstanceOf(FinancialPropertyController::class, app(PropertyController::class));
        $expected = [];
        foreach ([[4, null], [9, 120000]] as [$version, $monthly]) {
            $property = $this->property($owner, [
                'purpose'=>'rent', 'price'=>360000, 'monthly_rent'=>$monthly,
                'rental_term_months'=>12, 'advance_months'=>3, 'listing_input_version'=>$version,
            ]);
            $expected[$property->id] = [$version, $monthly];
            $this->withHeaders($headers)->getJson('/api/properties/'.$property->id)->assertOk()
                ->assertJsonPath('data.monthly_rent', $monthly)
                ->assertJsonPath('data.price', 360000)
                ->assertJsonPath('data.listing_input_version', $version)
                ->assertJsonPath('data.is_owner', true);
        }
        foreach (['/api/properties/mine/list', '/api/properties/mine/list?view=workspace'] as $url) {
            $rows = $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonCount(2, 'data')->json('data');
            foreach ($rows as $row) {
                $this->assertArrayHasKey('monthly_rent', $row);
                $this->assertSame($expected[$row['id']][0], $row['listing_input_version']);
                $this->assertSame($expected[$row['id']][1], $row['monthly_rent']);
                $this->assertSame(360000, $row['price']);
            }
        }
    }

    public function test_zero_monthly_rent_respects_the_database_boundary_and_sqlite_defensive_projection(): void
    {
        [$owner, $headers] = $this->actor('owner-zero-projection');
        $snapshot = ['purpose'=>'rent', 'price'=>360000, 'monthly_rent'=>0,
            'rental_term_months'=>12, 'advance_months'=>3, 'listing_input_version'=>4];
        if (DB::getDriverName() === 'pgsql') {
            // PostgreSQL cannot store this defensive legacy fixture. Prove the
            // actual constraint instead of disabling it to exercise the API.
            $this->assertPostgresRejectsZeroRent($owner, $snapshot);
            return;
        }
        $property = $this->property($owner, $snapshot);
        $this->withHeaders($headers)->getJson('/api/properties/'.$property->id)->assertOk()
            ->assertJsonPath('data.monthly_rent', 0)->assertJsonPath('data.price', 360000)
            ->assertJsonPath('data.listing_input_version', 4)->assertJsonPath('data.is_owner', true);
        foreach (['/api/properties/mine/list', '/api/properties/mine/list?view=workspace'] as $url) {
            $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.monthly_rent', 0)->assertJsonPath('data.0.price', 360000)
                ->assertJsonPath('data.0.listing_input_version', 4);
        }
    }

    public function test_owner_input_version_does_not_expand_public_or_other_account_access(): void
    {
        [$owner, $headers] = $this->actor('owner-boundary');
        [, $other] = $this->actor('other-boundary');
        $property = $this->property($owner, ['purpose'=>'rent', 'monthly_rent'=>120000, 'listing_input_version'=>7]);
        $url = '/api/properties/'.$property->id;
        $this->withHeaders(['Authorization'=>''])->getJson($url)->assertNotFound();
        $this->withHeaders($other)->getJson($url)->assertNotFound();
        $this->withHeaders($other)->getJson('/api/properties/mine/list?view=workspace')->assertOk()->assertJsonCount(0, 'data');
        Property::withoutEvents(fn () => $property->forceFill(['status'=>'published', 'review_status'=>'approved', 'published_at'=>now()])->save());
        foreach ([['Authorization'=>''], $other] as $viewer) {
            $this->withHeaders($viewer)->getJson($url)->assertOk()
                ->assertJsonPath('data.monthly_rent', 120000) // Existing public financial serializer remains unchanged.
                ->assertJsonPath('data.is_owner', false)
                ->assertJsonMissingPath('data.listing_input_version')
                ->assertJsonMissingPath('data.contact_phone');
        }
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.listing_input_version', 7);
    }

    public function test_text_edit_of_legacy_rent_never_infers_zero_from_missing_monthly_basis(): void
    {
        [$owner, $headers] = $this->actor('legacy-rent-edit');
        $property = $this->property($owner, [
            'purpose'=>'rent', 'price'=>360000, 'monthly_rent'=>null, 'listing_input_version'=>4,
            'rental_term_months'=>12, 'advance_months'=>3,
        ]);
        $url = '/api/properties/'.$property->id;
        $this->withHeaders($headers)->putJson($url.'/sai', [
            'broker_sai_rate_percent'=>25, 'platform_terms_decision'=>'accept',
        ])->assertOk();
        $term = PropertySaiTerm::findOrFail($property->fresh()->current_sai_term_id);
        $frozen = $term->getAttributes();
        $this->withHeaders($headers)->postJson($url, ['title'=>'عنوان جديد فقط', 'description'=>'تعديل وصفي لا يحدد إيجار الشهر'])
            ->assertOk()->assertJsonPath('data.price', 360000)->assertJsonPath('data.monthly_rent', null)
            ->assertJsonPath('data.listing_input_version', 4);
        $this->assertDatabaseHas('properties', [
            'id'=>$property->id, 'monthly_rent'=>null, 'price'=>360000, 'rental_term_months'=>12,
            'advance_months'=>3, 'current_sai_term_id'=>$term->id, 'listing_input_version'=>4,
        ]);
        $this->assertSame($frozen, $term->fresh()->getAttributes());
        $this->assertDatabaseCount('property_sai_terms', 1);
    }

    public function test_explicit_legacy_rent_update_still_uses_the_existing_monthly_times_advance_contract(): void
    {
        [$owner, $headers] = $this->actor('explicit-rent-edit');
        $property = $this->property($owner, [
            'purpose'=>'rent', 'price'=>360000, 'monthly_rent'=>null, 'listing_input_version'=>4,
            'rental_term_months'=>12, 'advance_months'=>3,
        ]);
        $url = '/api/properties/'.$property->id;
        $this->withHeaders($headers)->postJson($url, ['advance_months'=>2])
            ->assertUnprocessable()->assertJsonValidationErrors('monthly_rent');
        $this->withHeaders($headers)->postJson($url, ['monthly_rent'=>120000, 'rental_term_months'=>12, 'advance_months'=>2])
            ->assertOk()->assertJsonPath('data.monthly_rent', 120000)->assertJsonPath('data.price', 240000);
        $this->assertDatabaseHas('properties', [
            'id'=>$property->id, 'monthly_rent'=>120000, 'rental_term_months'=>12, 'advance_months'=>2, 'price'=>240000,
        ]);
    }

    public static function historicalRentSnapshots(): array
    {
        $cases = [];
        foreach ([4, 7, 9] as $version) foreach ([
            'missing-monthly'=>[null, 12, 3, 360000],
            'zero-monthly'=>[0, 12, 3, 360000],
            'missing-advance'=>[120000, null, null, 360000],
            'different-historical-price'=>[120000, 12, 3, 999999],
        ] as $name=>$values) $cases['v'.$version.'-'.$name] = [$version, ...$values];
        return $cases;
    }

    #[DataProvider('historicalRentSnapshots')]
    public function test_historical_rent_respects_storage_bounds_and_preserves_non_financial_edits(
        int $version, ?int $monthly, ?int $termMonths, ?int $advance, int $price,
    ): void {
        [$owner, $headers] = $this->actor('historical-rent');
        $snapshot = [
            'purpose'=>'rent', 'listing_input_version'=>$version, 'monthly_rent'=>$monthly,
            'rental_term_months'=>$termMonths, 'advance_months'=>$advance, 'price'=>$price,
            'price_display_mode'=>'includes_sai', 'rental_conditions'=>[],
        ];
        if ($monthly === 0 && DB::getDriverName() === 'pgsql') {
            // These versions remain guarded at the production database boundary;
            // SQLite separately exercises the defensive no-recalculation path.
            $this->assertPostgresRejectsZeroRent($owner, $snapshot);
            return;
        }
        $property = $this->property($owner, $snapshot);
        $url = '/api/properties/'.$property->id;
        $this->withHeaders($headers)->putJson($url.'/sai', [
            'broker_sai_rate_percent'=>25, 'platform_terms_decision'=>'accept',
        ])->assertOk();
        $term = PropertySaiTerm::findOrFail($property->fresh()->current_sai_term_id);
        $frozenTerm = $term->getAttributes();
        $financialKeys = array_flip(['purpose', 'price', 'currency', 'monthly_rent', 'rental_term_months',
            'advance_months', 'rental_conditions', 'price_display_mode', 'sai_policy_version', 'current_sai_term_id']);
        $financialBefore = array_intersect_key($property->fresh()->getAttributes(), $financialKeys);
        $this->withHeaders($headers)->postJson($url, [
            'title'=>'عنوان وصفي منقح', 'description'=>'لا يحدد هذا الطلب مبلغًا أو شروطًا مالية.', 'has_parking'=>true,
            'purpose'=>'rent', 'currency'=>'YER',
        ])->assertOk()->assertJsonPath('data.price', $price)->assertJsonPath('data.monthly_rent', $monthly);
        $fresh = $property->fresh();
        $this->assertSame('عنوان وصفي منقح', $fresh->title);
        $this->assertSame($financialBefore, array_intersect_key($fresh->getAttributes(), $financialKeys));
        $this->assertSame($frozenTerm, $term->fresh()->getAttributes());
        $this->assertDatabaseCount('property_sai_terms', 1);
        if ($version >= 6 && ($monthly === null || $monthly === 0)) {
            // Only unrelated edits bypass rent entry; an explicit invalid amount
            // still cannot enter through the current financial contract.
            $this->withHeaders($headers)->postJson($url, ['monthly_rent'=>$monthly])
                ->assertUnprocessable()->assertJsonValidationErrors('monthly_rent');
            $this->assertSame($financialBefore, array_intersect_key($property->fresh()->getAttributes(), $financialKeys));
        }
    }

    public function test_non_financial_edits_preserve_fixed_or_percentage_sai_and_pending_or_accepted_terms(): void
    {
        [$owner, $headers] = $this->actor('frozen-terms');
        foreach (['fixed', 'percentage'] as $mode) foreach (['accepted', 'pending'] as $status) {
            $property = $this->property($owner, [
                'purpose'=>'rent', 'price'=>120000, 'monthly_rent'=>120000, 'listing_input_version'=>7,
                'rental_conditions'=>[['kind'=>'duration', 'months'=>12], ['kind'=>'advance', 'months'=>3]],
                'rental_term_months'=>12, 'advance_months'=>3,
            ]);
            $url = '/api/properties/'.$property->id;
            $choice = ['sai_amount_type'=>$mode];
            $choice[$mode === 'fixed' ? 'fixed_sai_amount' : 'broker_sai_rate_percent'] = $mode === 'fixed' ? 30000 : 25;
            $choice[$status === 'pending' ? 'defer_platform_terms' : 'platform_terms_decision'] = $status === 'pending' ? true : 'accept';
            $this->withHeaders($headers)->putJson($url.'/sai', $choice)->assertOk();
            $term = PropertySaiTerm::findOrFail($property->fresh()->current_sai_term_id);
            $before = $term->getAttributes();
            $this->assertSame($status, $term->platform_terms_status);
            $this->withHeaders($headers)->postJson($url, ['title'=>'عنوان منقح '.$mode.' '.$status])
                ->assertOk()->assertJsonPath('data.monthly_rent', 120000)->assertJsonPath('data.price', 120000);
            $this->assertSame($term->id, $property->fresh()->current_sai_term_id);
            $this->assertSame($before, $term->fresh()->getAttributes());
        }
        $this->assertDatabaseCount('property_sai_terms', 4);
    }

    public function test_owned_legacy_floor_checkpoint_preserves_type_images_and_sai_through_title_only_promotion(): void
    {
        [$owner, $headers] = $this->actor('legacy-floor');
        $property = $this->property($owner, ['type'=>'floor', 'floor_number'=>'الثالث', 'listing_input_version'=>4]);
        $asset = app(PropertyIdentityService::class)->resolveOrCreateAsset($owner, $property->getAttributes());
        $property->forceFill(['property_asset_id'=>$asset->id])->save();
        $image = $property->images()->create(['path'=>'listing-originals/legacy-floor.jpg', 'sort_order'=>0, 'is_primary'=>true]);
        $this->withHeaders($headers)->putJson('/api/properties/'.$property->id.'/sai', [
            'sai_amount_type'=>'fixed', 'fixed_sai_amount'=>5000, 'platform_terms_decision'=>'accept',
        ])->assertOk();
        $term = PropertySaiTerm::findOrFail($property->fresh()->current_sai_term_id);
        $frozen = $term->getAttributes();
        $key = (string) Str::uuid(); $url = '/api/listing-editor-drafts/'.$key;
        $payload = $this->checkpoint($property, 'تعديل عنوان الدور القديم', ['property-'.$image->id]);
        $this->withHeaders($headers)->putJson($url, ['property_id'=>$property->id, 'expected_revision'=>0, 'payload'=>$payload])
            ->assertOk()->assertJsonPath('data.property_id', $property->id)->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.payload.type', 'floor')->assertJsonPath('data.payload.fields.floor_number', 'الثالث')
            ->assertJsonPath('data.payload.image_order', ['property-'.$image->id]);
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.payload.fields.title', $payload['fields']['title']);
        $this->withHeaders($headers)->postJson('/api/properties/'.$property->id, [
            'title'=>$payload['fields']['title'], 'editor_draft_key'=>$key, 'editor_draft_revision'=>1,
        ])->assertOk()->assertJsonPath('data.type', 'floor')->assertJsonPath('data.floor_number', 'الثالث')
            ->assertJsonPath('data.listing_input_version', 4)->assertJsonCount(1, 'data.images');
        $this->assertSame($term->id, $property->fresh()->current_sai_term_id);
        $this->assertSame($asset->id, $property->fresh()->property_asset_id);
        $this->assertSame('@whole_floor', $property->fresh()->propertyAsset->unit_number);
        $this->assertSame($frozen, $term->fresh()->getAttributes());
        $this->assertDatabaseCount('properties', 1);
        $this->assertDatabaseCount('property_images', 1);
        $this->assertDatabaseCount('property_sai_terms', 1);
    }

    public function test_title_only_legacy_unit_edit_preserves_the_existing_asset_and_input_version(): void
    {
        [$owner, $headers] = $this->actor('legacy-unit-identity');
        foreach ([3, 4, 5] as $version) {
            $property = $this->property($owner, [
                'listing_input_version'=>$version, 'building_reference'=>'عمارة الاختبار',
                'floor_number'=>'3', 'unit_number'=>(string) $version,
            ]);
            $asset = app(PropertyIdentityService::class)->resolveOrCreateAsset($owner, $property->getAttributes());
            $property->forceFill(['property_asset_id'=>$asset->id])->save();
            $identity = $asset->fresh()->getAttributes();
            $this->withHeaders($headers)->postJson('/api/properties/'.$property->id, ['title'=>'عنوان محفوظ '.$version])
                ->assertOk()->assertJsonPath('data.listing_input_version', $version)
                ->assertJsonPath('data.floor_number', '3')->assertJsonPath('data.unit_number', (string) $version);
            $this->assertSame($asset->id, $property->fresh()->property_asset_id);
            $this->assertSame($identity, $asset->fresh()->getAttributes());
        }
        $this->assertDatabaseCount('property_assets', 3);
    }

    public function test_existing_apartment_floor_outside_current_choices_is_retained_only_unchanged_on_its_linked_listing(): void
    {
        [$owner, $headers] = $this->actor('legacy-apartment');
        $property = $this->property($owner, ['floor_number'=>'8', 'listing_input_version'=>7]);
        $key = (string) Str::uuid(); $url = '/api/listing-editor-drafts/'.$key;
        $payload = $this->checkpoint($property, 'عنوان الدور الثامن');
        $this->withHeaders($headers)->putJson($url, ['property_id'=>$property->id, 'expected_revision'=>0, 'payload'=>$payload])
            ->assertOk()->assertJsonPath('data.payload.fields.floor_number', '8')->assertJsonPath('data.revision', 1);
        $payload['fields']['title'] = 'عنوان مراجع من جهاز ثان';
        $payload['fields']['floor_number'] = 'الثامن';
        $payload['checkpoint_key'] = (string) Str::uuid();
        // The persisted property link is sufficient; a client need not resend it on every save.
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>1, 'payload'=>$payload])
            ->assertOk()->assertJsonPath('data.payload.fields.floor_number', '8')->assertJsonPath('data.revision', 2);
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>1, 'payload'=>$payload])
            ->assertOk()->assertJsonPath('data.revision', 2);
        $changed = $payload; $changed['fields']['title'] = 'جسم آخر للمفتاح نفسه';
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>2, 'payload'=>$changed])->assertConflict();
        $changed['checkpoint_key'] = (string) Str::uuid();
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>1, 'payload'=>$changed])
            ->assertConflict()->assertJsonPath('code', 'draft_revision_conflict');
        $changed['fields']['floor_number'] = '9';
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>2, 'payload'=>$changed])
            ->assertUnprocessable()->assertJsonValidationErrors('fields.floor_number');
        $this->withHeaders($headers)->getJson($url)->assertOk()->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.payload.fields.title', $payload['fields']['title'])->assertJsonPath('data.payload.fields.floor_number', '8');
        $this->withHeaders($headers)->postJson('/api/properties/'.$property->id, [
            'title'=>$payload['fields']['title'], 'editor_draft_key'=>$key, 'editor_draft_revision'=>2,
        ])->assertOk()->assertJsonPath('data.floor_number', '8')->assertJsonPath('data.listing_input_version', 7);
        $this->assertSame('8', $property->fresh()->floor_number);
    }

    public static function legacyFloorKinds(): array
    {
        return ['apartment'=>['apartment', 7], 'whole-floor'=>['floor', 4]];
    }

    #[DataProvider('legacyFloorKinds')]
    public function test_full_flutter_v9_promotion_retains_the_owned_legacy_floor_asset_images_and_sai(string $type, int $version): void
    {
        [$owner, $headers] = $this->actor('flutter-legacy-floor');
        $property = $this->property($owner, [
            'type'=>$type, 'floor_number'=>'8', 'listing_input_version'=>$version, 'sai_policy_version'=>2,
            'unit_number'=>$type === 'floor' ? null : '2',
        ]);
        $asset = app(PropertyIdentityService::class)->resolveOrCreateAsset($owner, $property->getAttributes());
        $property->forceFill(['property_asset_id'=>$asset->id])->save();
        $assetBefore = $asset->fresh()->getAttributes();
        $image = $property->images()->create(['path'=>'listing-originals/full-legacy-floor.jpg', 'sort_order'=>0, 'is_primary'=>true]);
        $this->withHeaders($headers)->putJson('/api/properties/'.$property->id.'/sai', [
            'sai_amount_type'=>'fixed', 'fixed_sai_amount'=>10000, 'platform_terms_decision'=>'accept',
            'sai_policy_version'=>2, 'sai_choice_basis'=>'sale|YER|1000000',
        ])->assertOk();
        $term = PropertySaiTerm::findOrFail($property->fresh()->current_sai_term_id);
        $termBefore = $term->getAttributes();
        $key = (string) Str::uuid();
        $checkpoint = $this->checkpoint($property, 'عنوان كامل من Flutter', ['property-'.$image->id]);
        $checkpoint += ['sai_policy_version'=>2, 'sai_choice_confirmed'=>true, 'sai_choice_basis'=>'sale|YER|1000000',
            'sai_amount_type'=>'fixed', 'sai_terms_accepted'=>true];
        $checkpoint['fields'] += ['price'=>'1000000', 'fixed_sai_amount'=>'10000'];
        $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.$key, [
            'property_id'=>$property->id, 'expected_revision'=>0, 'payload'=>$checkpoint,
        ])->assertOk()->assertJsonPath('data.payload.sai_terms_accepted', true);
        // Match PropertyListingInput.toFormData: version 9, serialized conditions,
        // explicit facts and contact fields, plus the existing checkpoint revision.
        $input = $this->flutterV9Payload($property) + ['editor_draft_key'=>$key, 'editor_draft_revision'=>1];
        $this->withHeaders($headers)->post('/api/properties/'.$property->id, $input)
            ->assertOk()->assertJsonPath('data.type', $type)->assertJsonPath('data.floor_number', '8')
            ->assertJsonPath('data.listing_input_version', 9)->assertJsonPath('data.property_asset_id', $asset->id)
            ->assertJsonCount(1, 'data.images');
        $fresh = $property->fresh();
        $this->assertSame($asset->id, $fresh->property_asset_id);
        $this->assertSame($assetBefore, $asset->fresh()->getAttributes());
        $this->assertSame($image->id, $fresh->images()->sole()->id);
        $this->assertSame($term->id, $fresh->current_sai_term_id);
        $this->assertSame($termBefore, $term->fresh()->getAttributes());
        $this->withHeaders($headers)->getJson('/api/listing-editor-drafts/'.$key)
            ->assertOk()->assertJsonPath('data.property_id', $property->id)->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.payload.fields.floor_number', '8')->assertJsonPath('data.payload.sai_terms_accepted', true);
        $this->assertDatabaseCount('properties', 1);
        $this->assertDatabaseCount('property_assets', 1);
        $this->assertDatabaseCount('property_images', 1);
        $this->assertDatabaseCount('property_sai_terms', 1);
    }

    public function test_v9_floor_exception_cannot_create_change_or_borrow_a_legacy_floor(): void
    {
        [$owner, $headers] = $this->actor('flutter-floor-boundary');
        [, $foreign] = $this->actor('flutter-floor-other');
        $legacy = $this->property($owner, ['floor_number'=>'8', 'listing_input_version'=>7]);
        $ordinary = $this->property($owner, ['floor_number'=>'3', 'listing_input_version'=>7]);
        $anotherLegacy = $this->property($owner, ['floor_number'=>'8', 'listing_input_version'=>7]);
        $input = $this->flutterV9Payload($legacy);
        $this->withHeaders($headers)->post('/api/properties', $input)
            ->assertUnprocessable()->assertJsonValidationErrors('floor_number');
        $this->withHeaders($headers)->post('/api/properties', array_replace($input, ['type'=>'floor']))
            ->assertUnprocessable()->assertJsonValidationErrors('unit_occupies_entire_floor');
        $this->withHeaders($headers)->post('/api/properties/'.$legacy->id, array_replace($input, ['floor_number'=>'9']))
            ->assertUnprocessable()->assertJsonValidationErrors('floor_number');
        $this->withHeaders($headers)->post('/api/properties/'.$ordinary->id, $input + ['server_property_id'=>$legacy->id])
            ->assertUnprocessable()->assertJsonValidationErrors('floor_number');
        $this->withHeaders($foreign)->post('/api/properties/'.$legacy->id, $input)->assertForbidden();
        $key = (string) Str::uuid();
        $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.$key, [
            'property_id'=>$legacy->id, 'expected_revision'=>0, 'payload'=>$this->checkpoint($legacy, 'مرتبط بالأصل فقط'),
        ])->assertOk();
        $this->withHeaders($headers)->post('/api/properties/'.$anotherLegacy->id, $input + [
            'editor_draft_key'=>$key, 'editor_draft_revision'=>1,
        ])->assertConflict();
        Property::withoutEvents(fn () => $legacy->forceFill(['review_status'=>'under_review'])->save());
        $this->withHeaders($headers)->post('/api/properties/'.$legacy->id, $input)->assertConflict();
        $this->assertSame('8', $legacy->fresh()->floor_number);
        $this->assertSame('3', $ordinary->fresh()->floor_number);
        $this->assertSame(7, $anotherLegacy->fresh()->listing_input_version);
        $this->assertDatabaseCount('properties', 3);
        $this->assertDatabaseCount('property_assets', 0);
    }

    public function test_unlinked_or_forged_drafts_cannot_use_the_legacy_exception(): void
    {
        [$owner, $headers] = $this->actor('legacy-scope');
        [$other, $foreign] = $this->actor('legacy-scope-other');
        $legacy = $this->property($owner, ['type'=>'floor', 'floor_number'=>'8', 'listing_input_version'=>4]);
        $ordinary = $this->property($owner, ['floor_number'=>'3']);
        $payload = $this->checkpoint($legacy, 'لا ينشئ دورًا جديدًا');
        foreach ([[], ['property_id'=>$ordinary->id]] as $link) {
            $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.Str::uuid(), $link+['expected_revision'=>0, 'payload'=>$payload])
                ->assertUnprocessable()->assertJsonValidationErrors('payload.type');
        }
        $payload['server_property_id'] = $legacy->id;
        $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.Str::uuid(), ['expected_revision'=>0, 'payload'=>$payload])
            ->assertUnprocessable()->assertJsonValidationErrors('payload.type');
        $this->withHeaders($foreign)->putJson('/api/listing-editor-drafts/'.Str::uuid(), ['property_id'=>$legacy->id, 'expected_revision'=>0, 'payload'=>$payload])
            ->assertNotFound();
        $payload = $this->checkpoint($ordinary, 'لا يضيف دورًا ثامنًا'); $payload['fields']['floor_number'] = '8';
        foreach ([[], ['property_id'=>$ordinary->id]] as $link) {
            $this->withHeaders($headers)->putJson('/api/listing-editor-drafts/'.Str::uuid(), $link+['expected_revision'=>0, 'payload'=>$payload])
                ->assertUnprocessable()->assertJsonValidationErrors('fields.floor_number');
        }
        $this->assertDatabaseCount('listing_editor_drafts', 0);
        $this->assertDatabaseCount('properties', 2);
    }

    public function test_legacy_checkpoint_keeps_account_revision_and_expiry_boundaries(): void
    {
        [$owner, $headers] = $this->actor('legacy-lifecycle');
        [, $foreign] = $this->actor('legacy-lifecycle-other');
        $property = $this->property($owner, ['floor_number'=>'8', 'listing_input_version'=>7]);
        $other = $this->property($owner, ['floor_number'=>'8', 'listing_input_version'=>7]);
        $key = (string) Str::uuid(); $url = '/api/listing-editor-drafts/'.$key;
        $payload = $this->checkpoint($property, 'قيمة قديمة محفوظة');
        $this->withHeaders($headers)->putJson($url, ['property_id'=>$property->id, 'expected_revision'=>0, 'payload'=>$payload])->assertOk();
        $this->withHeaders($foreign)->getJson($url)->assertNotFound();
        $payload['checkpoint_key'] = (string) Str::uuid();
        $this->withHeaders($headers)->putJson($url, ['property_id'=>$other->id, 'expected_revision'=>1, 'payload'=>$payload])->assertConflict();
        Property::withoutEvents(fn () => $property->forceFill(['review_status'=>'under_review'])->save());
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>1, 'payload'=>$payload])->assertConflict();
        Property::withoutEvents(fn () => $property->forceFill(['review_status'=>'draft'])->save());
        $draft = ListingEditorDraft::where('user_id', $owner->id)->where('client_key', $key)->firstOrFail();
        $draft->created_at = now()->subDays(7); $draft->save();
        $this->withHeaders($headers)->getJson($url)->assertStatus(410);
        $this->withHeaders($headers)->putJson($url, ['expected_revision'=>1, 'payload'=>$payload])->assertStatus(410);
        $this->assertSame(1, $draft->fresh()->revision);
        $this->assertSame($property->id, $draft->fresh()->property_id);
        $this->assertSame('8', $draft->fresh()->payload['fields']['floor_number']);
    }

    private function assertPostgresRejectsZeroRent(User $owner, array $snapshot): void
    {
        $this->assertSame('pgsql', DB::getDriverName());
        $count = Property::query()->count();
        $level = DB::transactionLevel();
        try {
            // RefreshDatabase already owns the outer transaction. The nested
            // transaction supplies a savepoint so the natural CHECK failure
            // cannot leave later assertions in an aborted transaction.
            DB::transaction(fn () => $this->property($owner, $snapshot));
            $this->fail('PostgreSQL must reject zero monthly rent before an API read or edit.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
            $this->assertStringContainsString('properties_rental_financial_fields_check', $exception->getMessage());
        }
        $this->assertSame($level, DB::transactionLevel());
        $this->assertSame($count, Property::query()->count(), 'A rejected fixture must not create a property.');
    }

    private function flutterV9Payload(Property $property): array
    {
        return [
            'listing_input_version'=>9, 'sai_policy_version'=>2, 'title'=>'عنوان كامل من Flutter',
            'description'=>$property->description, 'purpose'=>$property->purpose, 'type'=>$property->type,
            'price'=>$property->price, 'currency'=>$property->currency, 'price_display_mode'=>'excludes_sai',
            'rental_conditions'=>'[]', 'tenure_type'=>'freehold', 'area_value'=>140, 'area_unit'=>'sqm',
            'bedrooms'=>3, 'bathrooms'=>2, 'has_parking'=>0, 'building_facade'=>'north',
            'unit_occupies_entire_floor'=>0, 'unit_number'=>$property->unit_number,
            'floor_number'=>$property->floor_number, 'address'=>$property->address,
            'latitude'=>$property->latitude, 'longitude'=>$property->longitude,
            'contact_phone'=>'+967771234567', 'contact_whatsapp'=>'',
        ];
    }

    private function checkpoint(Property $property, string $title, array $images = []): array
    {
        return [
            'editor_version'=>11, 'draft_kind'=>'saved', 'media_version'=>1, 'checkpoint_key'=>(string) Str::uuid(),
            'type'=>$property->type, 'purpose'=>$property->purpose, 'currency'=>$property->currency,
            'image_order'=>$images, 'fields'=>['title'=>$title, 'floor_number'=>$property->floor_number],
        ];
    }

    private function actor(string $name): array
    {
        $user = User::create([
            'name'=>'قبول اصطناعي '.$name, 'email'=>$name.'@doha-contract.example.test',
            'phone'=>'+96777'.substr(hash('sha256', $name), 0, 7), 'password'=>Hash::make('local-contract-fixture'),
            'phone_verified_at'=>now(), 'profile_completed_at'=>now(), 'identity_policy_version'=>2, 'account_status'=>'active',
        ]);
        $user->roles()->sync([Role::where('key', 'registered_user')->firstOrFail()->id=>['created_at'=>now()]]);
        AccountVerificationProfile::create(['user_id'=>$user->id, 'type'=>'broker', 'status'=>'approved', 'submitted_at'=>now(), 'reviewed_at'=>now()]);
        $token = 'doha_contract_'.hash('sha256', $name);
        $user->apiTokens()->create(['name'=>'test', 'token_hash'=>hash('sha256', $token), 'token_prefix'=>substr($token, 0, 12), 'expires_at'=>now()->addHour()]);
        return [$user, ['Authorization'=>'Bearer '.$token, 'Accept'=>'application/json']];
    }

    private function property(User $owner, array $overrides = []): Property
    {
        $property = Property::create(array_replace([
            'user_id'=>$owner->id, 'title'=>'عقار قبول اصطناعي', 'description'=>'وصف محفوظ',
            'purpose'=>'sale', 'type'=>'apartment', 'price'=>1000000, 'currency'=>'YER', 'listing_input_version'=>5,
            'area_value'=>140, 'area_m2'=>140, 'area_unit'=>'sqm', 'tenure_type'=>'freehold',
            'bedrooms'=>3, 'bathrooms'=>2, 'has_parking'=>false, 'building_facade'=>'north',
            'floor_number'=>'3', 'unit_number'=>'2', 'address'=>'صنعاء، حدة', 'latitude'=>15.3694, 'longitude'=>44.191,
            'status'=>'draft', 'review_status'=>'draft',
        ], $overrides));
        if (DB::getDriverName() === 'pgsql') DB::statement('UPDATE properties SET location=ST_SetSRID(ST_MakePoint(?, ?),4326)::geography WHERE id=?', [$property->longitude, $property->latitude, $property->id]);
        return $property;
    }
}
