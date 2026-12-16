<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Services\AiProviderAccess;
use App\Services\AiUsageMetrics;
use App\Services\GeminiClient;
use App\Services\PropertySemanticIndex;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiClosureIsolatedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'synthetic-signing-fixture', 'cache.default' => 'array', 'gemini.enabled' => true,
            'gemini.key' => 'synthetic-provider-fixture', 'gemini.timeout' => 5,
            'gemini.model' => 'gemini-3.1-flash-lite', 'ai_semantic.enabled' => true]);
        Http::preventStrayRequests();
        $this->mock(AiUsageMetrics::class)->shouldReceive('record')->andReturnNull()->byDefault();
    }

    public function test_missing_consent_blocks_interactive_and_queued_provider_traffic(): void
    {
        Http::fake();
        $access = $this->mock(AiProviderAccess::class);
        $access->shouldReceive('authorizeTransfer')->once()->with(['search_text'], null)->andThrow(
            new HttpResponseException(response()->json(['code' => 'ai_consent_required'], 428)));
        $access->shouldReceive('authorizeTransfer')->once()->with(['listing_index'], [55])->andThrow(
            new HttpResponseException(response()->json(['code' => 'ai_policy_unavailable'], 503)));
        $client = new GeminiClient;
        self::assertSame(428, $this->refusal(fn () => $this->search($client, 'سؤال اصطناعي'))->getStatusCode());
        self::assertSame(503, $this->refusal(fn () => $client->forSubjects([55], fn () => $client->embed('وصف منشور اصطناعي', false)))->getStatusCode());
        Http::assertNothingSent();
    }

    public function test_repeat_suppression_is_scoped_and_stores_no_answer(): void
    {
        config(['gemini.repeat_cooldown_seconds' => 10]);
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturnUsing(
            static fn (array $purposes, array $subjects) => $subjects);
        $inside = false;
        Http::fake(['generativelanguage.googleapis.com/*' => function () use (&$inside) {
            if (! $inside) {
                $inside = true;
                self::assertSame(429, $this->refusal(fn () => $this->search(new GeminiClient, 'حي معاصر', 11))->getStatusCode());
            }
            return $this->completed('{"set":{},"remove":[]}');
        }]);
        $this->search(new GeminiClient, 'حي معاصر', 11);
        self::assertSame(429, $this->refusal(fn () => $this->search(new GeminiClient, 'حي معاصر', 11))->getStatusCode());
        $this->search(new GeminiClient, 'حي معاصر', 22);
        $this->search(new GeminiClient, 'حي آخر', 11);
        Http::assertSentCount(3);
    }

    public function test_provider_backoff_stops_both_text_and_embedding_attempts(): void
    {
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturn([55]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['message' => 'provider private fixture'], 429,
            ['Retry-After' => '37'])]);
        $first = $this->refusal(fn () => $this->search(new GeminiClient, 'حي معاصر'));
        self::assertSame(429, $first->getStatusCode());
        self::assertSame('37', $first->headers->get('Retry-After'));
        self::assertStringNotContainsString('provider private fixture', $first->getContent());
        $second = $this->refusal(fn () => (new GeminiClient)->embed('طلب آخر', true));
        self::assertSame(429, $second->getStatusCode());
        self::assertGreaterThan(0, (int) $second->headers->get('Retry-After'));
        Http::assertSentCount(1);
    }

    public function test_revocation_is_rechecked_before_retry(): void
    {
        $access = $this->mock(AiProviderAccess::class);
        $access->shouldReceive('authorizeTransfer')->once()->ordered()->andReturn([55]);
        $access->shouldReceive('authorizeTransfer')->once()->ordered()->andThrow(
            new HttpResponseException(response()->json(['code' => 'ai_consent_required'], 428)));
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        self::assertSame(428, $this->refusal(fn () => $this->search(new GeminiClient, 'نص اصطناعي'))->getStatusCode());
        Http::assertSentCount(1);
    }

    public function test_model_and_metrics_distinguish_text_images_voice_and_vectors(): void
    {
        config(['gemini.support_model' => 'gemini-3.8-flash', 'gemini.support_thinking_level' => 'LOW']);
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturn([55]);
        $metrics = $this->mock(AiUsageMetrics::class);
        foreach (['support' => 'gemini-3.8-flash', 'support_image' => 'gemini-3.8-flash',
            'transcribe' => 'gemini-3.1-flash-lite', 'embedding_query' => GeminiClient::EMBEDDING_MODEL] as $task => $model) {
            $metrics->shouldReceive('record')->once()->withArgs(
                fn ($name, $code, $status, $elapsed, $data, $first = null) => $name === $task && $code === $model
                    && $status === 'none' && is_int($elapsed) && $data['promptTokenCount'] === 12 && $first === null);
        }
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) {
            if (str_ends_with($request->url(), ':embedContent')) {
                self::assertSame(768, $request['outputDimensionality']);
                return Http::response(['embedding' => ['values' => array_fill(0, 768, 2)], 'usageMetadata' => ['promptTokenCount' => 12]]);
            }
            return $this->completed('{"transcript":"نص تجريبي"}');
        }]);
        $client = new GeminiClient;
        $client->supportObject('support fixture', ['question' => 'سؤال'], []);
        $client->supportObject('support fixture', ['question' => 'صورة اختبار'], [], 'synthetic-jpeg-bytes');
        self::assertSame('نص تجريبي', $client->transcribe('synthetic-audio', 'audio/wav'));
        self::assertCount(768, $client->embed('بحث تجريبي', true));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'gemini-3.8-flash')
            && ($request['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null) === 'LOW');
    }

    public function test_index_fingerprints_include_the_current_grant_and_exclude_contacts(): void
    {
        $index = app(PropertySemanticIndex::class);
        $property = (new Property)->forceFill(['title' => 'واجهة تجارية', 'description' => 'شارع واسع 771234567',
            'contact_phone' => 'synthetic-contact', 'address' => 'synthetic-private-address', 'latitude' => 15.0]);
        $text = $index->text($property);
        self::assertSame("واجهة تجارية\nشارع واسع", $text);
        self::assertSame($index->fingerprint($text, 40), $index->fingerprint($index->text($property), 40));
        self::assertNotSame($index->fingerprint($text, 40), $index->fingerprint($text, 41));
        self::assertNotSame($index->fingerprint($text, 40), $index->fingerprint($text.' معدل', 40));
    }

    private function search(GeminiClient $client, string $text, ?int $actor = null): array
    {
        $generate = fn () => $client->forTask('search', fn () => $client->object('interpret', ['text' => $text], []));
        return $actor === null ? $generate() : $client->forSubjects([$actor], $generate);
    }

    private function completed(string $text)
    {
        return Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => $text]]]]],
            'usageMetadata' => ['promptTokenCount' => 12]]);
    }

    private function refusal(Closure $call)
    {
        try {
            $call();
        } catch (HttpResponseException $error) {
            return $error->getResponse();
        }
        self::fail('Expected a safe provider refusal.');
    }
}
