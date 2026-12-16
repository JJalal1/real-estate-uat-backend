<?php

namespace Tests\Feature;

use App\Services\AiFeatureQuota;
use App\Services\AiFeatureUsageStore;
use App\Services\AiProviderAccess;
use App\Services\AiUsageMetrics;
use App\Services\GeminiClient;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiFeatureQuotaTest extends TestCase
{
    private array $rows = [];
    private array $metered = [];
    private const FEATURES = [
        'smart_search' => 'search', 'semantic_search' => 'embedding_query', 'voice_transcription' => 'transcribe',
        'listing_assistant' => 'listing_extract', 'listing_description' => 'listing_description',
        'property_question' => 'property_question',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'synthetic-test-scope', 'cache.default' => 'array',
            'gemini.enabled' => true, 'gemini.key' => 'synthetic-fake-provider',
            'gemini.model' => 'gemini-3.1-flash-lite', 'gemini.timeout' => 5,
            'gemini.provider_stream' => false, 'gemini.repeat_cooldown_seconds' => 0]);
        $this->travelTo(Carbon::parse('2026-12-16T23:59:00+03:00'));
        Http::preventStrayRequests();
        $this->mock(AiFeatureUsageStore::class)->shouldReceive('change')->andReturnUsing(
            function (string $scope, Closure $change, $expires = null): bool {
                if ($expires === null && ! array_key_exists($scope, $this->rows)) return false;
                $updated = $change($this->rows[$scope] ?? []);
                if ($updated === null) return false;
                $this->rows[$scope] = $updated;
                return true;
            });
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturn([55]);
        $this->mock(AiUsageMetrics::class)->shouldReceive('record')->andReturnUsing(function ($task, $model, $outcome): void {
            $this->metered[] = [$task, $outcome];
        });
    }

    public function test_each_feature_has_five_uses_independent_of_account_client_and_retired_limits(): void
    {
        config(['gemini.daily_limit' => 1, 'gemini.user_daily_limit' => 1, 'gemini.task_daily_limits' => ['search' => 1]]);
        foreach (array_keys(self::FEATURES) as $feature) {
            for ($turn = 1; $turn <= 5; $turn++) {
                self::assertSame('ready', $this->operation(55, $feature, $turn));
            }
            $response = $this->refusal(fn () => $this->operation(55, $feature, 6));
            self::assertSame(429, $response->getStatusCode());
            self::assertSame('60', $response->headers->get('Retry-After'));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame($feature, $response->getData(true)['feature']);
            self::assertSame(5, $response->getData(true)['used']);
            self::assertSame('2026-12-17T00:00:00+03:00', $response->getData(true)['resets_at']);
            self::assertStringContainsString('محاولاتك الخمس', $response->getData(true)['message']);
            self::assertSame('ready', $this->operation(56, $feature, 1));
        }
        self::assertCount(12, $this->rows);
    }

    public function test_overlapping_clients_cannot_take_a_sixth_slot_and_failed_slots_are_reusable(): void
    {
        $enter = function (int $turn) use (&$enter) {
            return $this->operation(55, 'smart_search', $turn, function () use ($turn, &$enter) {
                if ($turn < 5) {
                    $enter($turn + 1);
                } else {
                    $busy = $this->refusal(fn () => $this->operation(55, 'smart_search', 6));
                    self::assertSame(409, $busy->getStatusCode());
                    self::assertSame('ai_operation_pending', $busy->getData(true)['code']);
                    self::assertSame('ready', $this->operation(55, 'semantic_search', 6));
                    self::assertSame('ready', $this->operation(56, 'smart_search', 6));
                }
                return $turn === 5 ? null : 'ready';
            }, fn ($result) => $result !== null);
        };
        $enter(1);
        self::assertSame('ready', $this->operation(55, 'smart_search', 6));
        self::assertSame('ai_feature_quota_exceeded', $this->refusal(fn () =>
            $this->operation(55, 'smart_search', 7))->getData(true)['code']);
    }

    public function test_provider_retry_has_two_metered_calls_and_only_one_use_and_failure_has_zero_uses(): void
    {
        $finished = ['candidates' => [['content' => ['parts' => [['text' => '{"set":{},"remove":[]}']]]]]];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push([], 503)->push($finished)->push([], 500)->push([], 503)->push($finished)]);
        $generate = function (int $turn) {
            $client = new GeminiClient;
            return $this->inRequest($turn, fn () => app(AiFeatureQuota::class)->run('smart_search',
                fn () => $client->forTask('search', fn () => $client->object('Interpret', ['turn' => $turn], []))));
        };
        self::assertSame([], $generate(1)['remove']);
        $replay = $this->refusal(fn () => $generate(1));
        self::assertSame(409, $replay->getStatusCode());
        self::assertSame('ai_operation_completed', $replay->getData(true)['code']);
        self::assertSame(503, $this->refusal(fn () => $generate(2))->getStatusCode());
        self::assertSame([], $generate(2)['remove']);
        Http::assertSentCount(5);
        self::assertSame([
            ['search', 'provider_http_503'], ['search', 'none'],
            ['search', 'provider_http_500'], ['search', 'provider_http_503'], ['search', 'none'],
        ], $this->metered);
        self::assertCount(2, array_values($this->rows)[0]);
    }

    public function test_support_images_and_background_embedding_remain_unlimited_by_user_quota(): void
    {
        config(['ai_semantic.enabled' => true, 'gemini.daily_limit' => 1]);
        Http::fake(['generativelanguage.googleapis.com/*' => fn ($request) => str_ends_with($request->url(), ':embedContent')
            ? Http::response(['embedding' => ['values' => array_fill(0, 768, 1)]])
            : Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]]])]);
        for ($turn = 1; $turn <= 5; $turn++) $this->operation(55, 'smart_search', $turn);
        $client = new GeminiClient;
        for ($turn = 1; $turn <= 6; $turn++) {
            $client->supportObject('Support', ['turn' => $turn], []);
            $client->supportObject('Support image', ['turn' => $turn], [], 'synthetic support image');
            $client->objectWithImage('Listing image', ['turn' => $turn], [], 'synthetic listing image');
            $client->comparePhotos('Compare', ['turn' => $turn], [], 'first fixture', 'second fixture');
            $client->embed('وصف اصطناعي '.$turn, false);
        }
        Http::assertSentCount(30);
        self::assertCount(30, $this->metered);
        self::assertCount(1, $this->rows);
    }

    public function test_midnight_refresh_retains_replay_protection_and_the_ledger_has_only_opaque_keys(): void
    {
        for ($turn = 1; $turn <= 5; $turn++) $this->operation(55, 'listing_assistant', $turn);
        $this->travel(1)->minutes();
        self::assertSame('ai_operation_completed', $this->refusal(fn () =>
            $this->operation(55, 'listing_assistant', 1))->getData(true)['code']);
        self::assertSame('ready', $this->operation(55, 'listing_assistant', 6));
        foreach ($this->rows as $scope => $entries) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $scope);
            foreach ($entries as $operation => $entry) {
                self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $operation);
                self::assertSame(['day', 'fingerprint', 'completed_at'], array_keys($entry));
            }
        }
    }

    public function test_legacy_same_payload_is_deduplicated_without_a_client_header(): void
    {
        $quota = app(AiFeatureQuota::class);
        $use = fn () => $this->inRequest(null, fn () => $quota->run('smart_search', function () use ($quota) {
            $quota->reserve('search', 55, hash('sha256', 'same legacy input'));
            return 'ready';
        }));
        self::assertSame('ready', $use());
        self::assertSame('ai_operation_completed', $this->refusal($use)->getData(true)['code']);
        $this->travel(31)->seconds();
        self::assertSame('ready', $use());
    }

    public function test_replay_detection_distinguishes_different_semantic_filters_with_the_same_embedding_input(): void
    {
        $quota = app(AiFeatureQuota::class);
        foreach (['عدن', 'صنعاء'] as $turn => $location) {
            $this->inRequest($turn, function () use ($quota, $location) {
                request()->merge(['mode' => 'semantic', 'filters' => ['search' => $location]]);
                $quota->run('semantic_search', fn () => $quota->reserve(
                    'embedding_query', 55, hash('sha256', 'same embedding input')));
            });
        }
        self::assertCount(2, array_values($this->rows)[0]);
    }

    public function test_an_expired_lease_cannot_complete_after_a_retry_takes_its_place(): void
    {
        $stale = $this->refusal(fn () => $this->operation(55, 'smart_search', 1, function () {
            $this->travel(121)->seconds();
            self::assertSame('ready', $this->operation(55, 'smart_search', 1));
            return 'stale result';
        }));
        self::assertSame(503, $stale->getStatusCode());
        self::assertCount(1, array_values($this->rows)[0]);
        self::assertSame('ai_operation_completed', $this->refusal(fn () =>
            $this->operation(55, 'smart_search', 1))->getData(true)['code']);
    }

    public function test_an_error_preparing_the_reply_does_not_charge_a_success(): void
    {
        $quota = app(AiFeatureQuota::class);
        $response = $this->refusal(fn () => $this->inRequest(1, fn () => $quota->run('smart_search', function () use ($quota) {
            $quota->reserve('search', 55, hash('sha256', 'test query 1'));
            return 'usable provider reply';
        }, respond: fn () => throw new HttpResponseException(response()->json([], 503)))));
        self::assertSame(503, $response->getStatusCode());
        self::assertSame('ready', $this->operation(55, 'smart_search', 1));
    }

    private function operation(int $account, string $feature, int $turn, ?Closure $work = null, ?Closure $usable = null): mixed
    {
        $quota = app(AiFeatureQuota::class);
        return $this->inRequest($turn, fn () => $quota->run($feature, function () use ($quota, $account, $feature, $turn, $work) {
            $quota->reserve(self::FEATURES[$feature], $account, hash('sha256', 'test query '.$turn));
            return $work === null ? 'ready' : $work();
        }, $usable));
    }

    private function inRequest(?int $turn, Closure $work): mixed
    {
        $previous = $this->app->make('request');
        $request = Request::create('/api/ai/search', 'POST');
        if ($turn !== null) $request->headers->set('X-Aqari-AI-Operation', sprintf('%032x', $turn));
        $request->headers->set('User-Agent', ['Aqari Android', 'Aqari iOS', 'Aqari Web'][($turn ?? 0) % 3]);
        $this->app->instance('request', $request);
        try {
            return $work();
        } finally {
            $this->app->instance('request', $previous);
        }
    }

    private function refusal(Closure $work): JsonResponse
    {
        try {
            $work();
        } catch (HttpResponseException $error) {
            return $error->getResponse();
        }
        self::fail('Expected an operation refusal.');
    }
}
