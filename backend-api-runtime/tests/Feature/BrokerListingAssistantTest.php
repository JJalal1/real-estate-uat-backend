<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class BrokerListingAssistantTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['gemini.enabled' => true, 'gemini.key' => 'fixture-key',
            'gemini.model' => 'gemini-3.1-flash-lite', 'gemini.daily_limit' => 200]);
        Http::preventStrayRequests();
    }

    private function response(array $fields): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode(['fields' => (object) $fields], JSON_UNESCAPED_UNICODE)]]]]]];
    }

    private function prepare(array $headers, string $message, array $facts = [], array $extra = [])
    {
        return $this->withHeaders($headers)->postJson('/api/ai/listing-draft',
            ['mode' => 'prepare', 'message' => $message, 'facts' => (object) $facts] + $extra);
    }

    public function test_preparation_requires_an_eligible_advertiser_and_owned_editable_property(): void
    {
        $input = ['mode' => 'copy', 'facts' => ['type' => 'apartment']];
        $this->postJson('/api/ai/listing-draft', $input)->assertUnauthorized();
        [, $ordinary] = $this->actor('ordinary', null);
        $this->withHeaders($ordinary)->postJson('/api/ai/listing-draft', $input)->assertOk();
        [$owner, $ownerHeaders] = $this->actor('owner', 'owner');
        $property = $this->listing($owner);
        $this->withHeaders($ownerHeaders)->postJson('/api/ai/listing-draft', $input)->assertOk();
        $this->withHeaders($ownerHeaders)->postJson('/api/ai/listing-draft', $input + ['property_id' => $property->id])->assertOk();
        [, $other] = $this->actor('other', 'broker');
        $this->withHeaders($other)->postJson('/api/ai/listing-draft', $input + ['property_id' => $property->id])->assertNotFound();
        $this->withHeaders($ownerHeaders)->putJson('/api/properties/'.$property->id.'/sai', ['sai_payer' => 'buyer'])->assertOk();
        $property->refresh();
        $property->update(['review_status' => 'submitted']);
        $this->withHeaders($ownerHeaders)->postJson('/api/ai/listing-draft', $input + ['property_id' => $property->id])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_proposals_generate_reviewable_copy_without_writing_or_publishing(): void
    {
        [$broker, $headers] = $this->actor('prepare', 'broker');
        $property = $this->listing($broker);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type' => 'apartment', 'purpose' => 'sale', 'bedrooms' => 4, 'bathrooms' => 2,
            'governorate' => 'صنعاء', 'district' => 'حدة', 'has_parking' => false,
            'title' => 'عنوان من الموديل لا نستخدمه',
        ]))]);
        $r = $this->prepare($headers, 'شقة للبيع في صنعاء، 4 غرف نوم وحمامين', [], ['property_id' => $property->id])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.source', 'ai')->assertJsonPath('data.requires_review', true)
            ->assertJsonPath('data.fields.bedrooms', 4)->assertJsonPath('data.fields.has_parking', false)
            ->assertJsonMissingPath('data.fields.title')->assertJsonPath('data.copy.title', 'شقة للبيع في حدة');
        $this->assertStringContainsString('4 غرف نوم', $r->json('data.copy.description'));
        $this->assertStringContainsString('لا يوجد موقف', $r->json('data.copy.description'));
        $this->assertStringNotContainsString('مصعد', $r->json('data.copy.description'));
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'title' => 'عنوان محفوظ', 'status' => 'draft', 'review_status' => 'draft']);
        $this->assertDatabaseCount('properties', 1);
        $this->assertDatabaseCount('property_sai_terms', 0);
    }

    public function test_recomposition_uses_only_selected_facts_without_calling_the_model(): void
    {
        [, $headers] = $this->actor('copy', 'broker');
        $r = $this->withHeaders($headers)->postJson('/api/ai/listing-draft', ['mode' => 'copy',
            'facts' => ['title' => 'عنواني المحفوظ', 'type' => 'apartment', 'purpose' => 'sale', 'bedrooms' => 3]])
            ->assertOk()->assertJsonPath('data.source', 'facts')->assertJsonPath('data.copy.title', 'عنواني المحفوظ');
        $this->assertStringNotContainsString('مصعد', $r->json('data.copy.description'));
        $this->assertStringNotContainsString('موقف', $r->json('data.copy.description'));
        $this->assertStringContainsString('3 غرف نوم', $r->json('data.copy.description'));
        $this->assertDatabaseCount('properties', 0);
        Http::assertNothingSent();
    }

    public function test_floor_does_not_propose_a_unit_in_prepare_or_direct_extraction(): void
    {
        [, $headers] = $this->actor('floor-not-unit', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type'=>'apartment', 'purpose'=>'rent', 'floor_number'=>'2', 'unit_number'=>'2',
        ]))]);
        $message = 'شقة للإيجار في صنعاء، الطابق الثاني';
        $facts = ['type'=>'apartment', 'purpose'=>'rent', 'floor_number'=>'2'];
        $prepared = $this->prepare($headers, $message, $facts)->assertOk()
            ->assertJsonPath('data.source', 'ai')->assertJsonPath('data.requires_review', true)
            ->assertJsonPath('data.fields.floor_number', '2');
        $this->assertArrayNotHasKey('unit_number', $prepared->json('data.fields'),
            'AQER_UNIT_NUMBER_GROUNDING: unit_number must be absent when only a floor is supplied');
        $direct = $this->withHeaders($headers)->postJson('/api/ai/listing-fields', ['message'=>$message, 'facts'=>$facts])
            ->assertOk()->assertJsonPath('data.fields.floor_number', '2')
            ->assertJsonPath('data.requires_review', true);
        $this->assertArrayNotHasKey('unit_number', $direct->json('data.fields'),
            'AQER_UNIT_NUMBER_GROUNDING: unit_number must be absent when only a floor is supplied');
        Http::assertSentCount(2);
        foreach (['properties', 'property_sai_terms', 'listing_editor_drafts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_explicit_unit_labels_replace_model_guesses_and_complete_sparse_proposals(): void
    {
        [, $headers] = $this->actor('explicit-unit', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type'=>'apartment', 'purpose'=>'rent', 'unit_number'=>'99',
        ]))]);
        foreach (['رقم الشقة: ٧'=>'7', 'الشقة رقم 21'=>'21', 'رقم الوحدة A-12'=>'A-12',
            'موضع الشقة: جهة اليمين'=>'جهة اليمين'] as $label=>$expected) {
            $this->prepare($headers, 'شقة للإيجار، الطابق الثاني، '.$label)
                ->assertOk()->assertJsonPath('data.source', 'ai')->assertJsonPath('data.fields.floor_number', '2')
                ->assertJsonPath('data.fields.unit_number', $expected)->assertJsonPath('data.requires_review', true);
        }
        $this->withHeaders($headers)->postJson('/api/ai/listing-fields', [
            'message'=>'رقم الشقة: ٨', 'facts'=>['type'=>'apartment', 'purpose'=>'rent'],
        ])->assertOk()->assertJsonPath('data.fields.unit_number', '8');
        Http::assertSentCount(5);
        foreach (['properties', 'property_sai_terms', 'listing_editor_drafts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_unmentioned_unit_does_not_overwrite_an_existing_advertiser_value(): void
    {
        [$broker, $headers] = $this->actor('current-unit', 'broker');
        $property = $this->listing($broker);
        $property->update(['unit_number'=>'B-8']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type'=>'apartment', 'purpose'=>'sale', 'floor_number'=>'2', 'unit_number'=>'2',
        ]))]);
        $facts = ['type'=>'apartment', 'purpose'=>'sale', 'unit_number'=>'B-8'];
        $this->prepare($headers, 'شقة للبيع، الطابق الثاني', $facts, ['property_id'=>$property->id])
            ->assertOk()->assertJsonPath('data.requires_review', true)->assertJsonMissingPath('data.fields.unit_number');
        $this->prepare($headers, 'شقة للبيع، رقم الشقة 3 أو 4', $facts, ['property_id'=>$property->id])
            ->assertOk()->assertJsonMissingPath('data.fields.unit_number');
        $this->prepare($headers, 'شقة للبيع، رقم الشقة 2 غير صحيح', $facts, ['property_id'=>$property->id])
            ->assertOk()->assertJsonMissingPath('data.fields.unit_number');
        $this->assertDatabaseHas('properties', ['id'=>$property->id, 'unit_number'=>'B-8', 'status'=>'draft', 'review_status'=>'draft']);
        $this->assertDatabaseCount('properties', 1);
        $this->assertDatabaseCount('property_sai_terms', 0);
        Http::assertSentCount(3);
    }

    public function test_unit_identity_parser_omits_unlabelled_ambiguous_negated_and_questioned_values(): void
    {
        $parser = app(\App\Services\ExplicitListingFacts::class);
        foreach (['الطابق الثاني', 'شقة للإيجار فيها 3 غرف', 'رقم الشقة غير معروف',
            'رقم الشقة unknown', 'رقم الشقة none', 'رقم الشقة N/A',
            'ليست الشقة رقم 2', 'ليس رقم الشقة 2', 'لا يوجد رقم الشقة 2',
            'رقم الشقة 2 أو 3', 'رقم الشقة 2، أو 3', 'رقم الشقة 2 أم 3',
            'رقم الشقة 2 إلى 3', 'رقم الشقة 2 حتى 3', 'رقم الشقة 2-3',
            'رقم الشقة 2 / 3', 'رقم الشقة 2 و3', 'رقم الشقة 2، 3', 'رقم الشقة 2.5',
            'رقم الشقة -2', 'رقم الشقة 2abc', 'رقم الشقة 2 ورقم الوحدة 3',
            'هل الشقة رقم 2؟', 'ربما الشقة رقم 2', 'رقم الشقة 2 غير مؤكد',
            'رقم الشقة 2 غير صحيح', 'الشقة رقم 2 ليست مؤكدة', 'ليس لدي رقم الشقة 2',
            'ليس عندي رقم الشقة 2', 'رقم الوحدة 2 مو صحيح',
            'موضع الشقة: اليمين أو اليسار', 'موضع الشقة غير معروف'] as $brief) {
            $this->assertNull($parser->unitNumber($brief), $brief);
        }
        foreach (['رقم الشقة ٢'=>'2', 'رقم الوحدة ۲۱'=>'21', 'الشقة رقم A-12'=>'A-12',
            'موقع الوحدة: اليسرى'=>'اليسرى'] as $brief=>$expected) {
            $this->assertSame($expected, $parser->unitNumber($brief), $brief);
        }
        Http::assertNothingSent();
    }

    public function test_literal_fallback_uses_the_same_explicit_unit_guard(): void
    {
        [, $headers] = $this->actor('fallback-unit', 'broker');
        config(['gemini.enabled'=>false]);
        $facts = ['type'=>'apartment', 'purpose'=>'rent', 'unit_number'=>'B-8'];
        $this->prepare($headers, 'شقة للإيجار، الطابق الثاني', $facts)->assertOk()
            ->assertJsonPath('data.source', 'text')->assertJsonPath('data.fields.floor_number', '2')
            ->assertJsonMissingPath('data.fields.unit_number');
        $this->prepare($headers, 'شقة للإيجار، رقم الشقة: ٩', $facts)->assertOk()
            ->assertJsonPath('data.source', 'text')->assertJsonPath('data.fields.unit_number', '9');
        $this->prepare($headers, 'شقة للإيجار، رقم الشقة: 9 أو 10', $facts)->assertOk()
            ->assertJsonMissingPath('data.fields.unit_number');
        Http::assertNothingSent();
        foreach (['properties', 'property_sai_terms', 'listing_editor_drafts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_rental_hidden_fields_foreign_money_and_new_whole_floor_claims_are_not_proposed(): void
    {
        [, $headers] = $this->actor('rental', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type' => 'apartment', 'purpose' => 'rent', 'monthly_rent' => 100, 'price' => 200,
            'currency' => 'USD', 'area_value' => 160, 'area_unit' => 'sqm', 'has_elevator' => true,
            'unit_occupies_entire_floor' => true, 'floor_number' => '3',
        ]))]);
        $r = $this->prepare($headers, 'شقة للإيجار')->assertOk()
            ->assertJsonMissingPath('data.fields.monthly_rent')->assertJsonMissingPath('data.fields.price')
            ->assertJsonMissingPath('data.fields.area_value')->assertJsonMissingPath('data.fields.has_elevator')
            ->assertJsonMissingPath('data.fields.unit_occupies_entire_floor')
            ->assertJsonPath('data.fields.floor_number', '3');
        $copy = $r->json('data.copy.description');
        foreach (['المساحة', 'مصعد', 'USD', 'الدور كامل'] as $claim) $this->assertStringNotContainsString($claim, $copy);
    }

    public function test_current_assistant_only_proposes_explicit_denomination_and_valid_menu_values(): void
    {
        [, $headers] = $this->actor('menu-denom','broker');
        config(['gemini.enabled'=>false]);
        $options = ['supports_sale_currencies'=>true, 'sai_policy_version'=>2];
        $this->prepare($headers, 'بيت للبيع، السعر 10000 ريال يمني جديد، السعي 500 ريال يمني جديد', [], $options)
            ->assertOk()->assertJsonPath('data.fields.currency','YER_NEW')
            ->assertJsonPath('data.fields.price',10000)->assertJsonPath('data.fields.fixed_sai_amount',500);
        $this->prepare($headers, 'بيت للبيع، السعر 10000 ريال يمني جديد، السعي 499 ريال يمني جديد', [], $options)
            ->assertOk()->assertJsonPath('data.fields.price',10000)->assertJsonMissingPath('data.fields.fixed_sai_amount');
        $this->prepare($headers, 'بيت للبيع، السعر 10000 ريال يمني قديم، السعي 500 ريال يمني جديد', [], $options)
            ->assertOk()->assertJsonMissingPath('data.fields.price')->assertJsonMissingPath('data.fields.fixed_sai_amount');
        $this->prepare($headers, 'بيت للبيع، السعر 10000 ريال يمني جديد', [], ['supports_sale_currencies'=>true])
            ->assertOk()->assertJsonMissingPath('data.fields.price');
    }

    public function test_provider_outage_retries_once_then_labels_literal_text_organization_honestly(): void
    {
        [, $headers] = $this->actor('fallback', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'private-provider-body']], 503)]);
        $r = $this->prepare($headers, "شقة للإيجار في صنعاء، ٣ غرف نوم، ٢ حمامات، الدور الثالث، الإيجار الشهري: ٧٥ ألف ريال يمني، بدون موقف")
            ->assertOk()->assertJsonPath('data.source', 'text')->assertJsonPath('data.fields.type', 'apartment')
            ->assertJsonPath('data.fields.purpose', 'rent')->assertJsonPath('data.fields.bedrooms', 3)
            ->assertJsonPath('data.fields.bathrooms', 2)->assertJsonPath('data.fields.floor_number', '3')
            ->assertJsonPath('data.fields.monthly_rent', 75000)->assertJsonPath('data.fields.has_parking', false)
            ->assertJsonPath('data.fields.governorate', 'صنعاء');
        $this->assertStringContainsString('تعذّر', $r->json('data.message'));
        $this->assertStringNotContainsString('fixture-key', $r->getContent());
        $this->assertStringNotContainsString('private-provider-body', $r->getContent());
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ai_daily_usage', ['day' => now('UTC')->toDateString(), 'request_count' => 2]);
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_literal_fallback_omits_ambiguity_unlabelled_amounts_and_foreign_currency(): void
    {
        [, $headers] = $this->actor('literal', 'broker');
        config(['gemini.enabled' => false]);
        $this->prepare($headers, 'فيلا أو شقة للبيع أو للإيجار في صنعاء أو في عدن، 3 غرف نوم أو 4 غرف نوم، للإيجار 3 غرف، يوجد مصعد وبدون مصعد')
            ->assertOk()->assertJsonPath('data.source', 'text')->assertJsonMissingPath('data.fields.type')
            ->assertJsonMissingPath('data.fields.purpose')->assertJsonMissingPath('data.fields.bedrooms')
            ->assertJsonMissingPath('data.fields.monthly_rent')->assertJsonMissingPath('data.fields.has_elevator')
            ->assertJsonMissingPath('data.fields.governorate');
        $this->prepare($headers, 'ليست فيلا، شقة للبيع، السعر: 50 ألف دولار')
            ->assertOk()->assertJsonPath('data.fields.type', 'apartment')
            ->assertJsonMissingPath('data.fields.price')->assertJsonMissingPath('data.fields.currency');
        Http::assertNothingSent();
    }

    public function test_sale_currency_proposals_preserve_price_and_fee_units_for_capable_editors(): void
    {
        [, $headers] = $this->actor('currency-proposal', 'broker');
        config(['gemini.enabled' => false]);
        $options = ['supports_sale_currencies' => true];
        foreach (['دولار' => 'USD', 'ريال سعودي' => 'SAR'] as $unit => $code) {
            $this->prepare($headers, "بيت للبيع، السعر: 50000 {$unit}، السعي: 2000 {$unit}", [], $options)
                ->assertOk()->assertJsonPath('data.fields.currency', $code)
                ->assertJsonPath('data.fields.price', 50000)->assertJsonPath('data.fields.fixed_sai_amount', 2000);
        }
        $this->prepare($headers, 'السعر: 80000', ['purpose' => 'sale', 'currency' => 'SAR'], $options)
            ->assertOk()->assertJsonPath('data.fields.currency', 'SAR')->assertJsonPath('data.fields.price', 80000);
        $this->prepare($headers, 'بيت للبيع، السعر: 50000 دولار، السعي: 2000 ريال سعودي', [], $options)
            ->assertOk()->assertJsonMissingPath('data.fields.price')->assertJsonMissingPath('data.fields.fixed_sai_amount');
        $this->prepare($headers, 'شقة للإيجار، الإيجار الشهري: 1000 دولار', [], $options)
            ->assertOk()->assertJsonMissingPath('data.fields.monthly_rent')->assertJsonMissingPath('data.fields.currency');
    }

    public function test_transient_retry_succeeds_and_counts_both_attempts(): void
    {
        [, $headers] = $this->actor('retry', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push([], 503)->push($this->response(['bedrooms' => 4]))]);
        $this->prepare($headers, '4 غرف نوم')->assertOk()->assertJsonPath('data.source', 'ai')->assertJsonPath('data.fields.bedrooms', 4);
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ai_daily_usage', ['day' => now('UTC')->toDateString(), 'request_count' => 2]);
    }

    public function test_proposed_commission_is_bounded_in_literal_copy_and_model_extraction(): void
    {
        [, $headers] = $this->actor('commission-review', 'broker');
        config(['gemini.enabled' => false]);
        $sale = ['purpose' => 'sale', 'price' => 1000.19, 'currency' => 'YER'];
        $rent = ['purpose' => 'rent', 'monthly_rent' => 1000, 'currency' => 'YER'];
        foreach ([
            ['السعي 5.01%', $sale], ['السعي 50.01 ريال', $sale],
            ['السعي 100.01%', $rent], ['السعي 1000.01 ريال', $rent],
            ['السعي 1.005%', $sale], ['السعي 20 ريال', ['purpose' => 'sale']],
            ['السعي 20 دولار', $sale],
        ] as [$brief, $facts]) {
            $response = $this->prepare($headers, $brief, $facts, ['supports_sale_currencies' => true])->assertOk()
                ->assertJsonMissingPath('data.fields.sai_amount_type')->assertJsonMissingPath('data.fields.fixed_sai_amount')
                ->assertJsonMissingPath('data.fields.broker_sai_rate_percent');
            $this->assertStringNotContainsString('السعي', $response->json('data.copy.description'));
        }
        $this->travel(1)->minutes();
        $this->prepare($headers, 'السعي 50 ريال', $sale)->assertOk()->assertJsonPath('data.fields.fixed_sai_amount', 50);
        $this->prepare($headers, 'السعي 100%', $rent)->assertOk()->assertJsonPath('data.fields.broker_sai_rate_percent', 100);
        $zero = $this->prepare($headers, 'السعي صفر ريال', $sale)->assertOk()->assertJsonPath('data.fields.fixed_sai_amount', 0);
        $this->assertStringNotContainsString('السعي', $zero->json('data.copy.description'));
        $response = $this->withHeaders($headers)->postJson('/api/ai/listing-draft', [
            'mode' => 'copy', 'facts' => $sale + ['sai_amount_type' => 'percentage', 'broker_sai_rate_percent' => 7],
        ])->assertOk();
        $this->assertStringNotContainsString('السعي', $response->json('data.copy.description'));

        config(['gemini.enabled' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'district' => 'حدة', 'fixed_sai_amount' => 10,
        ]))]);
        $this->withHeaders($headers)->postJson('/api/ai/listing-fields', ['message' => 'في حدة والسعي 800 ريال', 'facts' => $sale])
            ->assertOk()->assertJsonPath('data.fields.district', 'حدة')->assertJsonMissingPath('data.fields.fixed_sai_amount')
            ->assertJsonMissingPath('data.fields.sai_amount_type');
        $this->assertDatabaseCount('property_sai_terms', 0);
    }

    public function test_budget_prevents_retry_and_subsequent_outbound_cost_while_preserving_draft_help(): void
    {
        [, $headers] = $this->actor('budget', 'broker');
        config(['gemini.daily_limit' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $this->prepare($headers, 'شقة للبيع')->assertOk()->assertJsonPath('data.source', 'text');
        Cache::flush();
        $this->prepare($headers, 'شقة للبيع')->assertOk()->assertJsonPath('data.source', 'text');
        Http::assertSentCount(1);
        $this->assertDatabaseHas('ai_daily_usage', ['day' => now('UTC')->toDateString(), 'request_count' => 1]);
    }

    public function test_permanent_provider_failures_are_not_retried_and_bad_input_never_spends_budget(): void
    {
        [, $headers] = $this->actor('reject', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429)]);
        $this->prepare($headers, 'شقة')->assertOk()->assertJsonPath('data.source', 'text');
        Http::assertSentCount(1);
        $this->prepare($headers, 'انشر', ['status' => 'published'])->assertUnprocessable();
        $this->prepare($headers, str_repeat('a', 5001))->assertUnprocessable();
        Http::assertSentCount(1);
        $this->assertDatabaseCount('properties', 0);
    }

    private const OWNER_BRIEF = "شقة للايجار في اب شارع السبل ثلاث غرف واثنين حمامات\nويوجد موقف سيارات\nمطلوب ايجار مقدم ثلاثة اشهر وضمانه تجاريه\nالسعر مئة الف ريال ونسبة السعي 100%";

    private const PHONE_BRIEF = "شقة في اب شارع السيل ثلاث غرف واثنين حمامات دور ثالث\nيوجد موقف سيارات ومطلوب 100 الف ريال\nونسبة السعي 100%\nمطلوب ايجار ثلاثة اشهر مقدم";

    public function test_phone_recording_brief_keeps_floor_requested_rent_and_trailing_advance(): void
    {
        [, $headers] = $this->actor('phone-brief', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response(['type'=>'apartment']))]);
        $r = $this->prepare($headers, self::PHONE_BRIEF)->assertOk()->assertJsonPath('data.source', 'ai');
        $this->assertPhoneBrief($r);
        Http::assertSentCount(1);
    }

    public function test_phone_recording_brief_remains_complete_during_provider_failure(): void
    {
        [, $headers] = $this->actor('phone-offline', 'broker');
        config(['gemini.enabled'=>false]);
        $r = $this->prepare($headers, self::PHONE_BRIEF)->assertOk()->assertJsonPath('data.source', 'text');
        $this->assertPhoneBrief($r);
        Http::assertNothingSent();
    }

    private function assertPhoneBrief($response): void
    {
        foreach (['type'=>'apartment', 'purpose'=>'rent', 'governorate'=>'إب', 'street'=>'السيل',
            'bedrooms'=>3, 'bathrooms'=>2, 'floor_number'=>'3', 'has_parking'=>true,
            'monthly_rent'=>100000, 'currency'=>'YER', 'sai_amount_type'=>'percentage', 'broker_sai_rate_percent'=>100] as $key=>$value) {
            $response->assertJsonPath('data.fields.'.$key, $value);
        }
        $response->assertJsonPath('data.fields.rental_conditions.0.kind', 'advance')
            ->assertJsonPath('data.fields.rental_conditions.0.months', 3)
            ->assertJsonPath('data.requires_review', true)->assertJsonMissingPath('data.fields.latitude')
            ->assertJsonMissingPath('data.fields.longitude')->assertJsonMissingPath('data.fields.unit_number');
        foreach (['الدور الثالث', '100000 ريال', '3 أشهر', '100%'] as $fact) {
            $this->assertStringContainsString($fact, $response->json('data.copy.description'));
        }
        foreach (['properties', 'property_sai_terms', 'listing_editor_drafts'] as $table) $this->assertDatabaseCount($table, 0);
    }

    public function test_colloquial_completion_keeps_alternatives_negation_and_advance_amounts_unresolved(): void
    {
        $parser = app(\App\Services\ExplicitListingFacts::class);
        foreach ([
            'شقة للإيجار مطلوب 100 ألف ريال أو 200 ألف ريال',
            'شقة للإيجار مطلوب 100 ألف ريال مقدم',
            'شقة للإيجار مقدم مطلوب 100 ألف ريال',
            'شقة للإيجار مطلوب 300 ألف ريال لثلاثة أشهر',
            'شقة للبيع أو للإيجار مطلوب 100 ألف ريال',
            'شقة مطلوب 100 ألف ريال',
            'شقة للإيجار غير مطلوب 100 ألف ريال',
        ] as $brief) $this->assertArrayNotHasKey('monthly_rent', $parser->extract($brief), $brief);
        foreach (['شقة للإيجار ليس دور ثالث', 'شقة للإيجار دور ثالث أو رابع'] as $brief) {
            $this->assertArrayNotHasKey('floor_number', $parser->extract($brief), $brief);
        }
        $foreign = $parser->extract('شقة للإيجار مطلوب 100 ألف دولار');
        $this->assertSame('USD', $foreign['currency']);
        $this->assertSame(100000.0, $foreign['monthly_rent']);
    }

    public function test_complete_owner_brief_completes_sparse_ai_response_without_any_listing_write(): void
    {
        [, $headers] = $this->actor('complete-brief', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response(['type'=>'apartment']))]);
        $r = $this->prepare($headers, self::OWNER_BRIEF)->assertOk()->assertJsonPath('data.source','ai');
        $this->assertOwnerBrief($r);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('properties',0);
        $this->assertDatabaseCount('property_sai_terms',0);
        $this->assertDatabaseCount('listing_editor_drafts',0);
    }

    public function test_same_complete_owner_brief_is_usable_and_honestly_labelled_during_provider_failure(): void
    {
        [, $headers] = $this->actor('complete-offline', 'broker');
        config(['gemini.enabled'=>false]);
        $r = $this->prepare($headers, self::OWNER_BRIEF)->assertOk()->assertJsonPath('data.source','text');
        $this->assertOwnerBrief($r);
        $this->assertStringContainsString('تعذّر',$r->json('data.message'));
        Http::assertNothingSent();
        $this->assertDatabaseCount('properties',0);
        $this->assertDatabaseCount('property_sai_terms',0);
    }

    public function test_clear_labels_complete_ai_facts_without_losing_other_explicit_rental_requirements(): void
    {
        [, $headers] = $this->actor('complete-conflict', 'broker');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->response([
            'type'=>'apartment','purpose'=>'rent','bedrooms'=>4,'monthly_rent'=>100,
            'rental_conditions'=>[['kind'=>'special','text'=>'ممنوع التدخين']]]))]);
        $r = $this->prepare($headers,self::OWNER_BRIEF.' ممنوع التدخين')->assertOk()
            ->assertJsonPath('data.fields.bedrooms',3)->assertJsonPath('data.fields.monthly_rent',100000);
        $this->assertCount(3,$r->json('data.fields.rental_conditions'));
        $this->assertStringContainsString('ممنوع التدخين',$r->json('data.copy.description'));
    }

    public function test_explicit_parser_preserves_street_spelling_and_does_not_guess_missing_facts(): void
    {
        [, $headers] = $this->actor('street-only','broker');
        config(['gemini.enabled'=>false]);
        $this->prepare($headers,'شقة للإيجار في ذمار شارع الروضة، ثلاث غرف، لا يوجد موقف')
            ->assertOk()->assertJsonPath('data.fields.governorate','ذمار')->assertJsonPath('data.fields.street','الروضة')
            ->assertJsonPath('data.fields.bedrooms',3)->assertJsonPath('data.fields.has_parking',false)
            ->assertJsonMissingPath('data.fields.floor_number')->assertJsonMissingPath('data.fields.bathrooms')
            ->assertJsonMissingPath('data.fields.monthly_rent')->assertJsonMissingPath('data.fields.rental_conditions');
        Http::assertNothingSent();
    }

    public function test_unlabelled_counts_negation_and_alternative_amounts_are_not_promoted(): void
    {
        [, $headers] = $this->actor('ambiguous-words','broker');
        config(['gemini.enabled'=>false]);
        $this->prepare($headers,'شقة للإيجار، ثلاث غرف أو أربع غرف، السعر مئة ألف أو مئتين ألف، بدون ضمانة تجارية')
            ->assertOk()->assertJsonMissingPath('data.fields.bedrooms')->assertJsonMissingPath('data.fields.monthly_rent')
            ->assertJsonMissingPath('data.fields.rental_conditions');
        $this->prepare($headers,'ليست شقة، السعر غير معروف، الدور غير محدد')->assertOk()
            ->assertJsonMissingPath('data.fields.type')->assertJsonMissingPath('data.fields.price')->assertJsonMissingPath('data.fields.floor_number');
        Http::assertNothingSent();
    }

    public function test_arabic_cardinal_amounts_are_bounded_and_ambiguous_fragments_are_rejected(): void
    {
        $parser = app(\App\Services\ArabicListingNumber::class);
        foreach (['مئة ألف'=>100000.0,'مئتين وخمسين ألف'=>250000.0,'ثلاث مئة ألف'=>300000.0,
            'مليون ومئتين ألف'=>1200000.0,'خمسة وعشرين'=>25.0,'ثلاثة عشر'=>13.0,'١٢٥٫٥ ألف'=>125500.0,
            'واحد'=>1.0,'اثنين'=>2.0,'ثلاث'=>3.0,'٢٥٠٬٠٠٠'=>250000.0] as $input=>$expected) {
            $this->assertSame($expected,$parser->parse($input),$input);
        }
        foreach (['ثلاث أو خمس','3 4','مئة مليون مليون','سعر مناسب','1000000000001'] as $input) $this->assertNull($parser->parse($input),$input);
        Http::assertNothingSent();
    }

    private function assertOwnerBrief($response): void
    {
        foreach (['type'=>'apartment','purpose'=>'rent','governorate'=>'إب','street'=>'السبل',
            'bedrooms'=>3,'bathrooms'=>2,'has_parking'=>true,'monthly_rent'=>100000,
            'currency'=>'YER','sai_amount_type'=>'percentage','broker_sai_rate_percent'=>100] as $key=>$expected) $response->assertJsonPath('data.fields.'.$key,$expected);
        $response->assertJsonPath('data.fields.rental_conditions.0.kind','advance')->assertJsonPath('data.fields.rental_conditions.0.months',3)
            ->assertJsonPath('data.fields.rental_conditions.1.kind','guarantor')->assertJsonPath('data.requires_review',true)
            ->assertJsonMissingPath('data.fields.price')->assertJsonMissingPath('data.fields.floor_number')
            ->assertJsonMissingPath('data.fields.latitude')->assertJsonMissingPath('data.fields.unit_number');
        foreach (['إب','السبل','3 غرف نوم','حمامين','موقف','100000 ريال','3 أشهر','ضمانة تجارية','100%'] as $text) $this->assertStringContainsString($text,$response->json('data.copy.description'));
        $this->assertStringContainsString('إب',$response->json('data.copy.title'));
        $this->assertStringNotContainsString('YER',$response->json('data.copy.description'));
    }

    private function actor(string $name, ?string $type): array
    {
        $user = User::create(['name' => 'دلال اختباري', 'email' => $name.'@draft.example.test',
            'phone' => '+1202555'.substr(hash('sha256', $name), 0, 5), 'password' => Hash::make('fixture-pass'),
            'phone_verified_at' => now(), 'profile_completed_at' => now(), 'identity_policy_version' => 2, 'account_status' => 'active']);
        $user->roles()->sync([Role::where('key', 'registered_user')->firstOrFail()->id => ['created_at' => now()]]);
        if ($type) AccountVerificationProfile::create(['user_id' => $user->id, 'type' => $type,
            'status' => 'approved', 'submitted_at' => now(), 'reviewed_at' => now()]);
        $token = 'draft_fixture_'.$name;
        $user->apiTokens()->create(['name' => 'test', 'token_hash' => hash('sha256', $token),
            'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    private function listing(User $user): Property
    {
        return Property::create(['user_id' => $user->id, 'title' => 'عنوان محفوظ', 'description' => 'وصف محفوظ',
            'purpose' => 'sale', 'type' => 'apartment', 'price' => 50000000, 'currency' => 'YER', 'area_m2' => 140,
            'bedrooms' => 3, 'bathrooms' => 2, 'address' => 'صنعاء، حدة', 'latitude' => 15.3694, 'longitude' => 44.1910,
            'status' => 'draft', 'review_status' => 'draft']);
    }
}

