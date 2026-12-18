<?php

namespace Tests\Feature;

use App\Services\AiProviderAccess;
use App\Services\SmartSearchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GeminiSearchRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['gemini.enabled' => true, 'gemini.key' => 'synthetic-provider-key', 'gemini.model' => 'gemini-3.1-flash-lite',
            'gemini.efficient_prompts' => false, 'gemini.measure_usage' => true, 'gemini.provider_stream' => false,
            'gemini.repeat_cooldown_seconds' => 0]);
        Http::preventStrayRequests();
        $access = $this->partialMock(AiProviderAccess::class);
        $access->shouldReceive('authorizeTransfer')->with(['search_text'], null)->andReturn([55]);
        $access->shouldReceive('actor')->andReturnNull();
    }

    public function test_search_sends_the_compact_patch_schema_and_laravel_still_checks_lengths(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->answer(['set' => ['search' => str_repeat('X', 121)], 'remove' => []]))
            ->push($this->answer(['set' => ['floor_number' => str_repeat('X', 33)], 'remove' => []]))]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        $this->search(2)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringEndsWith('/v1beta/models/gemini-3.1-flash-lite:generateContent', $request->url());
            $format = $request['generationConfig']['responseFormat']['text'];
            $this->assertSame('APPLICATION_JSON', $format['mimeType']);
            $this->assertSame([
                'type' => 'object', 'additionalProperties' => false,
                'properties' => [
                    'set' => ['type' => 'object', 'additionalProperties' => true],
                    'remove' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required' => ['set', 'remove'],
            ], $format['schema']);
            $instruction = $request['systemInstruction']['parts'][0]['text'];
            $this->assertSame(1, preg_match('/Filter reference: (\{.*\})\./', $instruction, $reference));
            $filters = json_decode($reference[1], true, flags: JSON_THROW_ON_ERROR);
            $this->assertEqualsCanonicalizing(array_values(array_diff(SmartSearchService::FIELDS, ['type'])), array_keys($filters));
        }
    }

    public function test_compact_patch_can_add_change_and_remove_filters_while_preserving_other_choices(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($this->answer([
            'set' => ['min_parking_spaces' => 2, 'max_price' => 300000], 'remove' => ['min_price'],
        ]))]);

        $this->search(1, 'أضف موقفين للسيارة وخل سقف السعر ٣٠٠ ألف وألغ الحد الأدنى للسعر', [
            'type' => 'apartment', 'purpose' => 'sale', 'search' => 'إب', 'currency' => 'YER',
            'min_bedrooms' => 2, 'min_price' => 50000, 'max_price' => 200000,
            'south' => 13, 'north' => 16, 'west' => 42, 'east' => 45,
        ])->assertOk()->assertJsonPath('data.filters.min_parking_spaces', 2)->assertJsonPath('data.filters.max_price', 300000)
            ->assertJsonMissingPath('data.filters.min_price')->assertJsonPath('data.filters.type', 'apartment')
            ->assertJsonPath('data.filters.purpose', 'sale')->assertJsonPath('data.filters.search', 'إب')
            ->assertJsonPath('data.filters.currency', 'YER')->assertJsonPath('data.filters.min_bedrooms', 2)
            ->assertJsonPath('data.filters.south', 13)->assertJsonPath('data.filters.north', 16)
            ->assertJsonPath('data.filters.west', 42)->assertJsonPath('data.filters.east', 45);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidPatches')]
    public function test_invalid_provider_patch_releases_the_quota_reservation(array $patch): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->answer($patch))
            ->push($this->answer(['set' => ['max_price' => 85000], 'remove' => []]))]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        $this->assertSame([], json_decode(DB::table('ai_feature_usage')->soleValue('operations'), true));
        $this->search(1)->assertOk()->assertJsonPath('data.filters.max_price', 85000);
        Http::assertSentCount(2);
    }

    public static function invalidPatches(): array
    {
        return [
            'extra envelope member' => [['set' => (object) [], 'remove' => [], 'extra' => true]],
            'list instead of a set object' => [['set' => [], 'remove' => ['max_price']]],
            'unrecognized filter' => [['set' => ['status' => 'draft'], 'remove' => []]],
            'read-only removal' => [['set' => (object) [], 'remove' => ['advertiser_id']]],
            'retired filter removal' => [['set' => (object) [], 'remove' => ['has_elevator']]],
            'object instead of a removal list' => [['set' => (object) [], 'remove' => (object) []]],
            'indexed object instead of a removal list' => [['set' => (object) [], 'remove' => (object) ['max_price']]],
            'object instead of a removal name' => [['set' => (object) [], 'remove' => [(object) ['name' => 'max_price']]]],
            'removal beyond maximum length' => [['set' => (object) [], 'remove' => array_fill(0, count(SmartSearchService::FIELDS) + 1, 'min_price')]],
            'numeric string' => [['set' => ['max_price' => '100000'], 'remove' => []]],
            'numeric boolean' => [['set' => ['has_parking' => 1], 'remove' => []]],
            'fractional integer' => [['set' => ['min_bedrooms' => 2.5], 'remove' => []]],
            'null used to clear a field' => [['set' => ['max_price' => null], 'remove' => []]],
            'indexed object instead of a type list' => [['set' => ['types' => (object) ['land']], 'remove' => []]],
            'object instead of a property type' => [['set' => ['types' => [(object) ['name' => 'land']]], 'remove' => []]],
            'unknown enum value' => [['set' => ['types' => ['castle']], 'remove' => []]],
            'value outside bounds' => [['set' => ['min_parking_spaces' => 101], 'remove' => []]],
            'reversed price range' => [['set' => ['min_price' => 140000, 'max_price' => 100000], 'remove' => []]],
        ];
    }

    public function test_http_400_logs_only_safe_details_and_leaves_all_five_search_uses_available(): void
    {
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'raw-provider-secret', 'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                'fieldViolations' => [
                    ['field' => 'generation_config.response_format.text.schema.properties[private_value]'],
                    ['field' => 'generation_config.response_format.text.schema.properties[set].type',
                        'description' => 'private-search-value synthetic-provider-key'],
                ],
            ]]]], 400)->whenEmpty(Http::response($this->answer(['set' => ['types' => ['villa']], 'remove' => []])))]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable')
            ->assertDontSee('raw-provider-secret')->assertDontSee('provider_field')->assertDontSee('synthetic-provider-key');
        Http::assertSentCount(1);
        Log::shouldHaveReceived('notice')->with('Smart search model unavailable', [
            'reason' => 'provider_http_400', 'provider_http_status' => 400, 'provider_category' => 'invalid_argument',
            'provider_status' => 'INVALID_ARGUMENT', 'provider_field' => 'generationConfig.responseFormat.text.schema.properties.set.type',
        ])->once();
        $this->assertSame([], json_decode(DB::table('ai_feature_usage')->soleValue('operations'), true));
        $this->assertDatabaseHas('ai_task_usage', ['task' => 'search', 'outcome' => 'provider_http_400', 'requests' => 1]);

        // The first successful turn reuses the rejected operation ID and payload.
        for ($turn = 1; $turn <= 5; $turn++) {
            $this->search($turn)->assertOk()->assertJsonPath('data.filters.max_price', 90000);
        }
        $this->search(6)->assertTooManyRequests()->assertJsonPath('code', 'ai_feature_quota_exceeded')
            ->assertJsonPath('used', 5);
        Http::assertSentCount(6);
    }

    public function test_streaming_http_rejections_allowlist_the_category_and_reject_unfamiliar_fields(): void
    {
        config(['gemini.provider_stream' => true]);
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'INVALID_ARGUMENT',
                'message' => "The specified schema produces a constraint that has too many states for serving.\n"
                    .'* GenerateContentRequest.generation_config.response_format.text.schema: raw provider details']], 400)
            ->push(['error' => ['status' => 'PRIVATE_VALUE', 'message' => 'raw-private-text', 'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                'fieldViolations' => [['field' => 'generation_config.response_format.text.schema.properties[private_value]']],
            ]]]], 400)]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        $this->search(2)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        Http::assertSentCount(2);
        Log::shouldHaveReceived('notice')->with('Smart search model unavailable', [
            'reason' => 'provider_http_400', 'provider_http_status' => 400, 'provider_category' => 'schema_complexity',
            'provider_status' => 'INVALID_ARGUMENT', 'provider_field' => 'generationConfig.responseFormat.text.schema',
        ])->once();
        Log::shouldHaveReceived('notice')->with('Smart search model unavailable', [
            'reason' => 'provider_http_400', 'provider_http_status' => 400, 'provider_category' => 'unclassified',
        ])->once();
        Log::shouldHaveReceived('notice')->twice();
    }

    private function search(int $turn, ?string $message = null, array $filters = ['purpose' => 'sale', 'max_price' => 90000]): TestResponse
    {
        return $this->postJson('/api/ai/search', ['message' => $message ?? 'أبحث عن عقار بجوار شارع رئيسي '.$turn,
            'filters' => $filters, 'revision' => $turn],
            ['X-Aqari-AI-Operation' => sprintf('%032x', $turn)]);
    }

    private function answer(array $patch): array
    {
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
            'text' => json_encode($patch, JSON_THROW_ON_ERROR),
        ]]]]]];
    }
}
