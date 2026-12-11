<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class GeminiEfficiencyTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    public function test_streaming_filters_use_short_context_with_metering_and_no_thought_text(): void
    {
        config(['gemini.enabled' => true, 'gemini.key' => 'synthetic', 'gemini.efficient_prompts' => true,
            'gemini.provider_stream' => true, 'gemini.measure_usage' => true]);
        $events = [
            ['candidates' => [['content' => ['parts' => [['thought' => true, 'text' => 'private internal reasoning']]]]]],
            ['candidates' => [['content' => ['parts' => [['text' => '{"set":{"types":["villa"],']]]]]],
            ['candidates' => [['content' => ['parts' => [['text' => '"search":"مدينة مختلقة"},"remove":["max_price"]}']]], 'finishReason' => 'STOP']],
                'usageMetadata' => ['promptTokenCount' => 178, 'candidatesTokenCount' => 25, 'thoughtsTokenCount' => 3]],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(implode('', array_map(
            fn ($event) => 'data: '.json_encode($event, JSON_UNESCAPED_UNICODE)."\r\n\r\n", $events)), 200, ['Content-Type' => 'text/event-stream'])]);

        $this->postJson('/api/ai/search', ['message' => 'اشتي اخليها فلل جنب حدة',
            'filters' => ['purpose' => 'sale', 'max_price' => 90000, 'south' => 13.0, 'north' => 16.0, 'west' => 42.0, 'east' => 45.0],
            'revision' => 7])->assertOk()->assertJsonPath('data.revision', 7)
            ->assertJsonPath('data.filters.type', 'villa')->assertJsonPath('data.filters.max_price', 90000)
            ->assertJsonPath('data.filters.south', 13)->assertJsonMissingPath('data.filters.search');

        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $input = json_decode($request['contents'][0]['parts'][0]['text'], true);

            return str_contains($request->url(), 'gemini-3.1-flash-lite:streamGenerateContent?alt=sse')
                && $request['generationConfig']['thinkingConfig']['thinkingLevel'] === 'MINIMAL'
                && ! isset($input['current_filters']['south'], $input['property_schema'])
                && $input['current_filters']['max_price'] === 90000;
        });
        $this->assertDatabaseHas('ai_task_usage', ['task' => 'search', 'outcome' => 'none', 'requests' => 1,
            'input_tokens' => 178, 'output_tokens' => 25, 'thinking_tokens' => 3, 'first_chunks' => 1]);
        $this->assertSame(1, (int) DB::table('ai_daily_usage')->value('request_count'));
    }

    public function test_literal_yemeni_amendment_requires_no_provider_and_secrets_are_rejected(): void
    {
        config(['gemini.enabled' => false, 'gemini.efficient_prompts' => true]);
        Http::fake();
        $this->postJson('/api/ai/search', ['message' => 'دكان للبيع في ذمار',
            'filters' => ['max_price' => 100], 'revision' => 1])->assertOk()
            ->assertJsonPath('data.filters.type', 'shop')->assertJsonPath('data.filters.search', 'ذمار')
            ->assertJsonPath('data.filters.max_price', 100);
        $this->postJson('/api/ai/search', ['message' => 'كلمة المرور: synthetic-123',
            'filters' => [], 'revision' => 2])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_hallucinated_budget_and_currency_cannot_replace_existing_filters(): void
    {
        config(['gemini.enabled' => true, 'gemini.key' => 'synthetic', 'gemini.efficient_prompts' => true]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
            'content' => ['parts' => [['text' => '{"set":{"max_price":900,"currency":"USD","purpose":"rent"},"remove":[]}']]],
        ]]])]);
        $this->postJson('/api/ai/search', ['message' => 'اشتي دكان للبيع وسعره ٣٠٠ ألف ريال يمني',
            'filters' => ['max_price' => 500000, 'currency' => 'YER', 'purpose' => 'sale'], 'revision' => 2])
            ->assertOk()->assertJsonPath('data.filters.max_price', 500000)
            ->assertJsonPath('data.filters.currency', 'YER')->assertJsonPath('data.filters.purpose', 'sale');
    }
}
