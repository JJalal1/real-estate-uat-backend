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

class Wave3AiAssistantTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['gemini.enabled' => true, 'gemini.key' => 'fixture-server-key',
            'gemini.model' => 'gemini-3.1-flash-lite', 'gemini.daily_limit' => 200]);
        Http::preventStrayRequests();
    }

    private function model(array $value): void
    {
        // A fresh factory prevents a previous fake callback from answering a
        // later follow-up. Keep the different responses and all assertions.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => function ($request) use ($value) {
            // generateContent uses a protobuf enum, unlike Interactions' MIME string.
            $this->assertSame('APPLICATION_JSON', $request['generationConfig']['responseFormat']['text']['mimeType']);
            $this->assertStringNotContainsString('fixture-server-key', $request->url());
            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($value, JSON_UNESCAPED_UNICODE)]]]]]]);
        }]);
    }

    public function test_followups_keep_context_add_a_budget_and_remove_only_rooms(): void
    {
        $this->model(['set' => ['type' => 'apartment', 'purpose' => 'rent', 'search' => 'صنعاء', 'min_bedrooms' => 3], 'remove' => []]);
        $first = $this->postJson('/api/ai/search', ['message' => 'شقة للإيجار في صنعاء ثلاث غرف', 'filters' => (object) [], 'revision' => 0])
            ->assertOk()->assertJsonPath('data.revision', 0)->json('data.filters');
        $this->model(['set' => ['min_price' => 50000, 'max_price' => 100000], 'remove' => []]);
        $next = $this->postJson('/api/ai/search', ['message' => 'خلي السعر بين 50 ألف و100 ألف', 'filters' => $first, 'revision' => 1])
            ->assertOk()->assertJsonPath('data.filters.type', 'apartment')->assertJsonPath('data.filters.purpose', 'rent')
            ->assertJsonPath('data.filters.search', 'صنعاء')->assertJsonPath('data.filters.min_bedrooms', 3)->json('data.filters');
        Http::assertSent(function ($r) use ($first): bool {
            $input = json_decode($r['contents'][0]['parts'][0]['text'], true);
            return $input['current_filters'] === $first && $r->hasHeader('x-goog-api-key', 'fixture-server-key')
                && ! str_contains($r->url(), 'fixture-server-key') && ! isset($r['tools']);
        });
        $this->model(['set' => (object) [], 'remove' => ['min_bedrooms']]);
        $this->postJson('/api/ai/search', ['message' => 'شيل شرط الثلاث غرف', 'filters' => $next, 'revision' => 2])
            ->assertOk()->assertJsonMissingPath('data.filters.min_bedrooms')->assertJsonPath('data.filters.min_price', 50000)
            ->assertJsonPath('data.filters.max_price', 100000)->assertJsonPath('data.filters.search', 'صنعاء');
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_unknown_model_fields_and_invalid_ranges_never_change_data(): void
    {
        foreach ([['set' => ['publish' => true], 'remove' => []],
            ['set' => ['min_price' => 100000, 'max_price' => 50000], 'remove' => []],
            ['set' => ['user_id' => 1], 'remove' => []]] as $bad) {
            $this->model($bad);
            $this->postJson('/api/ai/search', ['message' => 'ابحث', 'filters' => ['purpose' => 'rent'], 'revision' => 3])
                ->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        }
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_room_and_bathroom_phrases_do_not_add_or_change_a_budget(): void
    {
        $scope = ['purpose' => 'rent', 'south' => 15.34, 'west' => 44.16, 'north' => 15.39, 'east' => 44.21];

        foreach (['ثلاث غرف نوم وحمامان' => 2, '٣ غرف نوم، و٢ حمام' => 0] as $message => $incorrectPrice) {
            $this->model(['set' => ['min_bedrooms' => 3, 'min_bathrooms' => 2, 'min_price' => $incorrectPrice], 'remove' => []]);
            $filters = $this->postJson('/api/ai/search', ['message' => $message, 'filters' => $scope, 'revision' => 1])
                ->assertOk()->json('data.filters');
            $this->assertEquals($scope + ['min_bedrooms' => 3, 'min_bathrooms' => 2], $filters);
        }

        $current = $scope + ['min_price' => 50000, 'max_price' => 100000, 'currency' => 'YER'];
        $this->model(['set' => ['min_bedrooms' => 3, 'min_bathrooms' => 2, 'min_price' => 0, 'currency' => 'USD'], 'remove' => ['max_price']]);
        $this->postJson('/api/ai/search', ['message' => 'أريد ثلاث غرف نوم وحمامان', 'filters' => $current, 'revision' => 2])
            ->assertOk()->assertJsonPath('data.filters.min_price', 50000)->assertJsonPath('data.filters.max_price', 100000)
            ->assertJsonPath('data.filters.currency', 'YER');
    }

    public function test_room_change_allows_an_explicit_budget_change_or_removal(): void
    {
        $current = ['purpose' => 'rent', 'min_price' => 50000, 'max_price' => 100000, 'currency' => 'YER'];
        $this->model(['set' => ['min_bedrooms' => 3, 'max_price' => 120000], 'remove' => []]);
        $this->postJson('/api/ai/search', ['message' => 'ثلاث غرف وخل سقف السعر ١٢٠ ألف', 'filters' => $current, 'revision' => 1])
            ->assertOk()->assertJsonPath('data.filters.min_bedrooms', 3)->assertJsonPath('data.filters.min_price', 50000)
            ->assertJsonPath('data.filters.max_price', 120000);

        $this->model(['set' => ['min_bedrooms' => 3], 'remove' => ['min_price']]);
        $this->postJson('/api/ai/search', ['message' => 'ثلاث غرف وألغ الحد الأدنى للسعر', 'filters' => $current, 'revision' => 2])
            ->assertOk()->assertJsonMissingPath('data.filters.min_price')->assertJsonPath('data.filters.max_price', 100000);
    }

    public function test_followup_preserves_exact_map_and_source_constraints_and_rejects_model_changes_to_them(): void
    {
        $scope = ['governorate' => 'تعز', 'advertiser_id' => 25, 'spotlight' => true,
            'latitude' => 13.58, 'longitude' => 44.02, 'radius_km' => 10,
            'south' => 13.5, 'west' => 44.0, 'north' => 13.7, 'east' => 44.2,
            'area_polygon' => '[[44.0,13.5],[44.2,13.5],[44.1,13.7],[44.0,13.5]]'];
        $this->model(['set' => ['max_price' => 400], 'remove' => []]);
        $filters = $this->postJson('/api/ai/search', ['message' => 'الميزانية أربعمئة دولار',
            'filters' => $scope + ['purpose' => 'rent', 'currency' => 'USD'], 'revision' => 1])
            ->assertOk()->assertJsonPath('data.filters.max_price', 400)->json('data.filters');
        foreach ($scope as $key => $value) $this->assertEquals($value, $filters[$key]);
        foreach ([['set' => ['advertiser_id' => 99], 'remove' => []],
            ['set' => (object) [], 'remove' => ['area_polygon']]] as $invalid) {
            $this->model($invalid);
            $this->postJson('/api/ai/search', ['message' => 'تابع', 'filters' => $filters, 'revision' => 2])
                ->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        }
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_contextual_suggestions_and_manual_filters_are_checked_server_side(): void
    {
        $this->model(['set' => ['type' => 'land'], 'remove' => []]);
        $this->postJson('/api/ai/search', ['message' => 'خلها أرض', 'filters' => ['purpose' => 'sale', 'min_bedrooms' => 3, 'has_elevator' => true], 'revision' => 5])
            ->assertOk()->assertJsonMissingPath('data.filters.min_bedrooms')->assertJsonMissingPath('data.filters.has_elevator')
            ->assertJsonPath('data.filters.purpose', 'sale')->assertJsonPath('data.suggestions.0', 'min_area_m2');
        $this->postJson('/api/ai/search', ['message' => 'تابع', 'filters' => ['status' => 'draft'], 'revision' => 6])->assertUnprocessable();
    }

    public function test_current_elevator_true_and_false_reach_discovery_and_saved_search_without_unknown_matches(): void
    {
        [$owner, $headers] = $this->actor('current-elevator', 'owner');
        $present = $this->listing($owner, ['type' => 'office', 'section_elevator' => true]);
        $absent = $this->listing($owner, ['type' => 'office', 'section_elevator' => false, 'has_elevator' => true]);
        $legacyPresent = $this->listing($owner, ['type' => 'office', 'has_elevator' => true]);
        $this->listing($owner, ['type' => 'office']); // Unknown does not mean false.
        $this->listing($owner, ['type' => 'office', 'section_elevator' => true, 'status' => 'draft', 'review_status' => 'draft']);

        foreach ([true, false] as $available) {
            $this->model(['set' => ['has_section_elevator' => $available], 'remove' => []]);
            $filters = $this->postJson('/api/ai/search', [
                'message' => $available ? 'أريد مكتبًا فيه مصعد' : 'أريد مكتبًا بدون مصعد',
                'filters' => ['type' => 'office', 'purpose' => 'sale', 'currency' => 'YER', 'max_price' => 50000000],
                'revision' => 1,
            ])->assertOk()->assertJsonPath('data.filters.has_section_elevator', $available)
                ->assertJsonMissingPath('data.filters.has_elevator')->json('data.filters');
            Http::assertSent(function ($request): bool {
                $fields = $this->modelFilterReference($request['systemInstruction']['parts'][0]['text']);
                return $fields['has_section_elevator'] === ['type' => 'boolean']
                    && ! array_key_exists('has_elevator', $fields);
            });
            $expected = $available ? [$present->id, $legacyPresent->id] : [$absent->id];
            $ids = array_column($this->getJson('/api/properties?'.http_build_query($filters))->assertOk()->json('data'), 'id');
            sort($ids);
            $this->assertSame($expected, $ids);
            $this->withHeaders($headers)->postJson('/api/saved-searches', [
                'name' => 'Synthetic elevator '.($available ? 'present' : 'absent'), 'filters' => $filters, 'alert_frequency' => 'off',
            ])->assertCreated()->assertJsonPath('data.filters.has_section_elevator', $available)
                ->assertJsonPath('data.matching_count', count($expected));
        }
    }

    public function test_elevator_followup_preserves_context_and_removes_only_the_requested_current_filter(): void
    {
        $current = ['types' => ['apartment', 'office'], 'purpose' => 'rent', 'currency' => 'YER', 'max_price' => 100000,
            'has_section_elevator' => false, 'south' => 15, 'west' => 44, 'north' => 16, 'east' => 45];
        $this->model(['set' => ['has_section_elevator' => true], 'remove' => []]);
        $next = $this->postJson('/api/ai/search', [
            'message' => 'غير شرط المصعد إلى وجود مصعد', 'filters' => $current, 'revision' => 2,
        ])->assertOk()->assertJsonPath('data.filters.has_section_elevator', true)->json('data.filters');
        $this->assertSameFilters(array_replace($current, ['has_section_elevator' => true]), $next);
        $this->model(['set' => (object) [], 'remove' => ['has_section_elevator']]);
        $next = $this->postJson('/api/ai/search', [
            'message' => 'ألغ شرط المصعد فقط', 'filters' => $next, 'revision' => 3,
        ])->assertOk()->assertJsonMissingPath('data.filters.has_section_elevator')->json('data.filters');
        unset($current['has_section_elevator']);
        $this->assertSameFilters($current, $next);

        $this->model(['set' => (object) [], 'remove' => []]);
        $this->postJson('/api/ai/search', [
            'message' => 'تابع', 'filters' => ['type' => 'apartment', 'purpose' => 'rent', 'has_elevator' => true], 'revision' => 4,
        ])->assertOk()->assertJsonMissingPath('data.filters.has_elevator')->assertJsonMissingPath('data.filters.has_section_elevator');
    }

    public function test_existing_category_filters_survive_ai_followups_and_use_the_shared_model_enums(): void
    {
        $cases = [
            ['type' => 'house', 'min_parking_spaces' => 2, 'has_separate_majlis' => true, 'has_majlis_bathroom' => false,
                'min_floors' => 2, 'min_total_units' => 3],
            ['type' => 'land', 'land_use' => 'residential', 'min_street_width' => 12.5],
            ['type' => 'villa', 'has_yard' => false],
            ['type' => 'office', 'min_office_rooms' => 3, 'has_section_elevator' => false],
            ['type' => 'farm', 'farm_water_source' => 'well', 'farm_crop_type' => 'fruit'],
            ['type' => 'shop', 'min_shop_openings' => 2, 'min_street_width' => 8.5],
        ];
        foreach ($cases as $filters) {
            $current = $filters + ['purpose' => 'sale', 'currency' => 'YER', 'max_price' => 100000000];
            $this->model(['set' => ['max_price' => 80000000], 'remove' => []]);
            $next = $this->postJson('/api/ai/search', [
                'message' => 'خل سقف السعر ثمانين مليون', 'filters' => $current, 'revision' => 1,
            ])->assertOk()->json('data.filters');
            $this->assertSameFilters(array_replace($current, ['max_price' => 80000000]), $next);
        }
        Http::assertSent(function ($request): bool {
            $fields = $this->modelFilterReference($request['systemInstruction']['parts'][0]['text']);
            return $fields['land_use']['enum'] === ['residential', 'commercial', 'agricultural', 'mixed']
                && $fields['farm_water_source']['enum'] === ['well', 'network', 'rain', 'other']
                && $fields['farm_crop_type']['enum'] === ['fruit', 'vegetables', 'grains', 'mixed', 'other'];
        });
    }

    private function modelFilterReference(string $instruction): array
    {
        $this->assertSame(1, preg_match('/Filter reference: (\{.*\})\./', $instruction, $reference));
        return json_decode($reference[1], true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_ai_category_changes_clear_only_inapplicable_facts_and_preserve_budget(): void
    {
        $this->model(['set' => ['farm_water_source' => 'rain', 'farm_crop_type' => 'grains'], 'remove' => []]);
        $next = $this->postJson('/api/ai/search', [
            'message' => 'مزرعة تعتمد على المطر وزراعتها حبوب',
            'filters' => ['type' => 'farm', 'purpose' => 'sale', 'max_price' => 50000000, 'farm_water_source' => 'well', 'farm_crop_type' => 'fruit'],
            'revision' => 1,
        ])->assertOk()->assertJsonPath('data.filters.farm_water_source', 'rain')->assertJsonPath('data.filters.farm_crop_type', 'grains')
            ->assertJsonPath('data.filters.max_price', 50000000)->json('data.filters');
        $this->model(['set' => ['type' => 'land', 'land_use' => 'residential'], 'remove' => []]);
        $this->postJson('/api/ai/search', ['message' => 'خلها أرض سكنية', 'filters' => $next, 'revision' => 2])
            ->assertOk()->assertJsonPath('data.filters.land_use', 'residential')
            ->assertJsonMissingPath('data.filters.farm_water_source')->assertJsonMissingPath('data.filters.farm_crop_type')
            ->assertJsonPath('data.filters.max_price', 50000000);
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_invalid_current_category_filters_or_model_patches_cannot_broaden_the_search(): void
    {
        foreach ([['type' => 'land', 'land_use' => 'unknown'], ['type' => 'farm', 'farm_crop_type' => 0],
            ['type' => 'office', 'has_section_elevator' => 'false'], ['type' => 'office', 'min_office_rooms' => 101]] as $filters) {
            $this->postJson('/api/ai/search', ['message' => 'تابع', 'filters' => $filters, 'revision' => 1])->assertUnprocessable();
        }
        Http::assertNothingSent();
        foreach ([['has_section_elevator' => 'false'], ['land_use' => 'unknown'], ['farm_water_source' => 'unknown'],
            ['min_floors' => 51], ['min_street_width' => 0], ['has_elevator' => true], ['user_id' => 1]] as $set) {
            $this->model(['set' => $set, 'remove' => []]);
            $this->postJson('/api/ai/search', [
                'message' => 'تابع', 'filters' => ['purpose' => 'sale', 'max_price' => 50000000], 'revision' => 2,
            ])->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        }
        $this->assertDatabaseCount('properties', 0);
        $this->assertDatabaseCount('saved_property_searches', 0);
    }

    public function test_disabled_provider_and_quota_failures_keep_manual_path_and_hide_secrets(): void
    {
        config(['gemini.enabled' => false]);
        $this->getJson('/api/ai/capabilities')->assertOk()->assertExactJson(['data' => ['available' => false, 'manual_filters_available' => true]]);
        $this->postJson('/api/ai/search', ['message' => 'شقة', 'filters' => (object) [], 'revision' => 0])->assertStatus(503);
        Http::assertNothingSent();
        config(['gemini.enabled' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'private-provider-details']], 429)]);
        $r = $this->postJson('/api/ai/search', ['message' => 'شقة', 'filters' => (object) [], 'revision' => 0])->assertStatus(429)->assertHeader('Retry-After','60');
        $this->assertStringNotContainsString('fixture-server-key', $r->getContent());
        $this->assertStringNotContainsString('private-provider-details', $r->getContent());
    }

    public function test_retired_shared_budget_has_no_effect_on_provider_metrics(): void
    {
        config(['gemini.daily_limit' => 1, 'gemini.user_daily_limit' => 1, 'gemini.task_daily_limits' => ['search' => 1]]);
        $this->model(['set' => (object) [], 'remove' => []]);
        $request = ['message' => 'شقة', 'filters' => (object) [], 'revision' => 0];
        $this->postJson('/api/ai/search', $request)->assertOk();
        $this->postJson('/api/ai/search', array_replace($request, ['message' => 'أرض']))->assertOk();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('ai_daily_usage', ['day' => now('UTC')->toDateString(), 'request_count' => 2]);
        $this->travel(1)->days();
        $this->postJson('/api/ai/search', $request)->assertOk();
        Http::assertSentCount(3);
    }

    public function test_listing_helper_is_owned_authorized_and_non_mutating(): void
    {
        [$owner, $headers] = $this->actor('owner', 'owner');
        $property = $this->listing($owner, ['status' => 'draft', 'review_status' => 'draft']);
        $this->model(['fields' => ['title' => 'شقة مضاءة في صنعاء', 'bedrooms' => 3]]);
        $this->withHeaders($headers)->postJson('/api/ai/listing-fields', ['message' => 'شقة مضاءة في صنعاء ثلاث غرف', 'facts' => ['type' => 'apartment']])
            ->assertOk();
        $this->withHeaders($headers)->postJson('/api/ai/listing-fields', ['message' => 'شقة مضاءة في صنعاء ثلاث غرف',
            'property_id' => $property->id, 'facts' => ['type' => 'apartment']])->assertOk()->assertJsonPath('data.requires_review', true);
        $this->assertDatabaseHas('properties', ['id' => $property->id, 'title' => 'شقة في صنعاء', 'status' => 'draft']);
        [$other, $otherHeaders] = $this->actor('other', 'broker');
        $this->withHeaders($otherHeaders)->postJson('/api/ai/listing-fields', ['message' => 'غيّر', 'property_id' => $property->id, 'facts' => (object) []])->assertNotFound();
        $this->model(['fields' => ['status' => 'published', 'current_sai_term_id' => 1]]);
        $this->withHeaders($otherHeaders)->postJson('/api/ai/listing-fields', ['message' => 'انشر', 'facts' => (object) []])->assertStatus(503);
        $this->assertDatabaseCount('properties', 1);
    }

    public function test_description_is_composed_only_from_verified_facts(): void
    {
        [, $headers] = $this->actor('description', 'broker');
        $this->model(['fact_order' => ['type', 'purpose', 'area_value', 'bedrooms'], 'tone' => 'direct']);
        $r = $this->withHeaders($headers)->postJson('/api/ai/listing-description', ['facts' => ['type' => 'apartment', 'purpose' => 'sale',
            'area_value' => 150, 'area_unit' => 'sqm', 'bedrooms' => 3]])->assertOk()->assertJsonPath('data.requires_review', true);
        $this->assertStringContainsString('تبلغ مساحتها 150 م²', $r->json('data.description'));
        $this->assertStringContainsString('3 غرف نوم', $r->json('data.description'));
        $this->assertStringNotContainsString('غرف النوم:', $r->json('data.description'));
        $this->assertStringNotContainsString('تعرّف على هذا العقار', $r->json('data.description'));
        $this->assertStringNotContainsString('مصعد', $r->json('data.description'));
        $this->assertDatabaseCount('properties', 0);
    }

    public function test_property_answers_reject_invented_quotes_and_private_properties(): void
    {
        [$owner] = $this->actor('answers', 'broker');
        $property = $this->listing($owner);
        $this->model(['keys' => [], 'quote' => 'يوجد مسبح وحديقة واسعة']);
        $this->postJson('/api/properties/'.$property->id.'/ask', ['question' => 'هل يوجد مسبح؟'])->assertOk()->assertJsonPath('data.not_mentioned', true);
        $this->model(['keys' => ['bedrooms', 'area_value'], 'quote' => '']);
        $r = $this->postJson('/api/properties/'.$property->id.'/ask', ['question' => 'كم الغرف والمساحة؟'])->assertOk();
        $this->assertStringContainsString('غرف النوم: 3', $r->json('data.answer'));
        $this->assertStringContainsString('المساحة: 140', $r->json('data.answer'));
        $draft = $this->listing($owner, ['status' => 'draft', 'review_status' => 'draft']);
        $this->postJson('/api/properties/'.$draft->id.'/ask', ['question' => 'ما المعلومات؟'])->assertNotFound();
        Http::assertSentCount(1);
    }

    private function actor(string $name, string $type): array
    {
        $user = User::create(['name' => 'معلن خيالي', 'email' => $name.'@ai.example.test', 'phone' => '+1202666'.substr(hash('sha256', $name), 0, 5),
            'password' => Hash::make('fixture-pass'), 'phone_verified_at' => now(), 'profile_completed_at' => now(),
            'identity_policy_version' => 2, 'account_status' => 'active']);
        $user->roles()->sync([Role::where('key', 'registered_user')->firstOrFail()->id => ['created_at' => now()]]);
        AccountVerificationProfile::create(['user_id' => $user->id, 'type' => $type, 'status' => 'approved', 'submitted_at' => now(), 'reviewed_at' => now()]);
        $token = 'ai_fixture_'.$name;
        $user->apiTokens()->create(['name' => 'test', 'token_hash' => hash('sha256', $token), 'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addHour()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }

    private function assertSameFilters(array $expected, array $actual): void
    {
        // JSON object member order is not part of the contract. Values and
        // array order remain strict, especially false versus zero or absence.
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    private function listing(User $owner, array $changes = []): Property
    {
        return Property::create(array_merge(['user_id' => $owner->id, 'title' => 'شقة في صنعاء', 'description' => 'موقع قريب من الخدمات.',
            'purpose' => 'sale', 'type' => 'apartment', 'price' => 50000000, 'currency' => 'YER', 'area_m2' => 140,
            'bedrooms' => 3, 'bathrooms' => 2, 'address' => 'صنعاء، حدة', 'latitude' => 15.3694, 'longitude' => 44.1910,
            'status' => 'published', 'review_status' => 'approved'], $changes));
    }
}
