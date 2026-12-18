<?php

namespace Tests\Feature;

use App\Services\AiProviderAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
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

    public function test_search_omits_unsupported_length_keywords_and_laravel_still_enforces_both_limits(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push($this->answer(['search' => str_repeat('X', 121)]))
            ->push($this->answer(['floor_number' => str_repeat('X', 33)]))]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        $this->search(2)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertStringEndsWith('/v1beta/models/gemini-3.1-flash-lite:generateContent', $request->url());
            $format = $request['generationConfig']['responseFormat']['text'];
            $this->assertSame('APPLICATION_JSON', $format['mimeType']);
            $this->assertSame(['set', 'remove'], $format['schema']['required']);
            $properties = $format['schema']['properties']['set']['properties'];
            $this->assertSame(['type' => 'string'], $properties['search']);
            $this->assertSame(['type' => 'string'], $properties['floor_number']);
        }
    }

    public function test_http_400_logs_only_safe_details_and_leaves_all_five_search_uses_available(): void
    {
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'raw-provider-secret', 'details' => [[
                '@type' => 'type.googleapis.com/google.rpc.BadRequest',
                'fieldViolations' => [
                    ['field' => 'generation_config.response_format.text.schema.properties[private_value]'],
                    ['field' => 'generation_config.response_format.text.schema.properties[set].properties[search].type',
                        'description' => 'private-search-value synthetic-provider-key'],
                ],
            ]]]], 400)->whenEmpty(Http::response($this->answer(['types' => ['villa']])))]);

        $this->search(1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable')
            ->assertDontSee('raw-provider-secret')->assertDontSee('provider_field')->assertDontSee('synthetic-provider-key');
        Http::assertSentCount(1);
        Log::shouldHaveReceived('notice')->with('Smart search model unavailable', [
            'reason' => 'provider_http_400', 'provider_http_status' => 400, 'provider_category' => 'invalid_argument',
            'provider_status' => 'INVALID_ARGUMENT', 'provider_field' => 'generationConfig.responseFormat.text.schema.properties.set.properties.search.type',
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

    private function search(int $turn): TestResponse
    {
        return $this->postJson('/api/ai/search', ['message' => 'أبحث عن عقار بجوار شارع رئيسي '.$turn,
            'filters' => ['purpose' => 'sale', 'max_price' => 90000], 'revision' => $turn],
            ['X-Aqari-AI-Operation' => sprintf('%032x', $turn)]);
    }

    private function answer(array $set): array
    {
        return ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [[
            'text' => json_encode(['set' => $set, 'remove' => []], JSON_THROW_ON_ERROR),
        ]]]]]];
    }
}
