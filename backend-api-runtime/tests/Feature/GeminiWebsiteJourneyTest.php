<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\WebSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GeminiWebsiteFixture as Fixture;
use Tests\TestCase;

class GeminiWebsiteJourneyTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://gemini-fixture.example.invalid';
    private const PURPOSES = ['smart_search' => 'search_text', 'semantic_search' => 'search_text',
        'voice_transcription' => 'voice', 'listing_assistant' => 'listing_text', 'listing_description' => 'listing_text',
        'property_question' => 'property_question'];
    private const RESULT_PATHS = ['smart_search' => 'data.filters.min_bedrooms', 'semantic_search' => 'meta.vector_status',
        'voice_transcription' => 'data.transcript', 'listing_assistant' => 'data.fields.bedrooms',
        'listing_description' => 'data.description', 'property_question' => 'data.answer'];

    private string|array $provider = 'ok';
    private array $transfers = [];
    private ?string $cookie = null;
    private ?string $csrf = null;
    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-18T23:54:00+03:00'));
        Fixture::configure(self::ORIGIN);
        Fixture::fake(fn () => $this->provider, function (string $task): void {
            $this->transfers[] = $task;
        });
    }

    public function test_one_cookie_session_uses_each_feature_then_checks_midnight_and_account_isolation(): void
    {
        $first = Fixture::account(1);
        $second = Fixture::account(2);
        $this->property = Fixture::property($second);
        Fixture::index($this->property);
        $this->assertSame(['embedding_listing'], $this->transfers);

        $this->login($first);
        $this->requestAsBrowser('GET', '/api/auth/me')->assertOk()->assertJsonPath('data.user.id', $first->id);
        $this->requestAsBrowser('GET', '/api/legal-documents')->assertOk()->assertJsonCount(10, 'data');
        foreach (Fixture::DOCUMENTS as $key) {
            $this->requestAsBrowser('GET', '/api/legal-documents/'.$key.'/'.Fixture::VERSION)
                ->assertOk()->assertJsonPath('data.sha256', Fixture::document($key)['sha256']);
        }

        foreach (self::PURPOSES as $feature => $purpose) {
            $this->feature($feature, 0)->assertStatus(428)->assertJsonPath('consent.purpose', $purpose);
        }
        $this->assertSame(['embedding_listing'], $this->transfers);
        $this->requestAsBrowser('PUT', '/api/ai/privacy/property_question', $this->decision('declined'))->assertOk();
        $this->feature('property_question', 0)->assertStatus(428);
        foreach (array_unique(self::PURPOSES) as $purpose) $this->grant($purpose);

        // Allow the independent short request budgets to expire before the five-per-day exercise.
        $this->travel(61)->seconds();
        foreach (self::PURPOSES as $feature => $purpose) {
            for ($turn = 1; $turn <= 5; $turn++) {
                $this->feature($feature, $turn, prepare: $feature === 'listing_assistant' && $turn === 1)
                    ->assertOk()->assertJsonStructure(['data']);
            }
            $this->feature($feature, 6)->assertTooManyRequests()
                ->assertJsonPath('code', 'ai_feature_quota_exceeded')->assertJsonPath('feature', $feature)
                ->assertJsonPath('used', 5)->assertJsonPath('resets_at', '2026-12-19T00:00:00+03:00');
            $this->assertSame(5, $this->completed($first, $feature));
        }
        $this->assertCount(31, $this->transfers);
        $this->feature('smart_search', 1)->assertConflict()->assertJsonPath('code', 'ai_operation_completed');
        $this->assertCount(31, $this->transfers);

        $this->travelTo(Carbon::parse('2026-12-19T00:00:01+03:00'));
        foreach (self::RESULT_PATHS as $feature => $path) {
            $result = $this->feature($feature, 12)->assertOk();
            $this->assertNotNull($result->json($path));
            $this->assertSame(1, $this->completed($first, $feature));
        }
        $this->requestAsBrowser('PUT', '/api/ai/privacy/voice', ['decision' => 'revoked'])->assertOk();
        $this->feature('voice_transcription', 13)->assertStatus(428);
        $this->assertSame(1, $this->completed($first, 'voice_transcription'));

        $oldCookie = $this->cookie;
        $oldProof = $this->csrf;
        $this->login($second);
        $this->requestAsBrowser('POST', '/api/ai/search', [], [WebSessionService::CSRF_HEADER => $oldProof])
            ->assertStatus(419)->assertJsonPath('code', 'WEB_SESSION_CSRF_INVALID');
        $this->feature('smart_search', 12)->assertStatus(428);
        $this->grant('search_text');
        $this->feature('smart_search', 12)->assertOk();
        $this->assertSame(1, $this->completed($second, 'smart_search'));
        $this->cookie = $oldCookie;
        $this->requestAsBrowser('GET', '/api/auth/me')->assertUnauthorized();
    }

    public function test_short_request_budgets_isolate_login_cookie_exchange_voice_and_accounts(): void
    {
        $first = Fixture::account(1);
        $second = Fixture::account(2);
        $this->login($first);
        for ($attempt = 1; $attempt < 12; $attempt++) {
            $this->requestAsBrowser('POST', '/api/auth/login')->assertUnprocessable();
        }
        $this->requestAsBrowser('POST', '/api/auth/login', [], ['X-Forwarded-For' => '203.0.113.50'])->assertTooManyRequests();
        $this->requestAsBrowser('POST', '/api/auth/web-session')->assertUnauthorized();
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->requestAsBrowser('POST', '/api/ai/transcribe')->assertUnprocessable();
        }
        $this->requestAsBrowser('POST', '/api/ai/transcribe')->assertTooManyRequests()->assertHeader('X-RateLimit-Limit', '6');
        $this->requestAsBrowser('POST', '/api/ai/search')->assertUnprocessable();
        $this->requestAsBrowser('POST', '/api/ai/listing-description')->assertUnprocessable();
        $bearer = app(ApiTokenService::class)->issue($second, request())['plain_text_token'];
        $this->requestAsBrowser('POST', '/api/ai/transcribe', [], ['Authorization' => 'Bearer '.$bearer])->assertUnprocessable();
        $this->assertSame([], $this->transfers);
    }

    public function test_extraction_uses_the_compact_schema_and_rejects_another_advertisers_draft(): void
    {
        $first = Fixture::account(1);
        $private = Fixture::property(Fixture::account(2), false);
        $this->login($first);
        $this->grant('listing_text');
        $brief = ['message' => 'شقة للبيع فيها ثلاث غرف، السعر 25000000 ريال', 'facts' => [], 'sai_policy_version' => 2];
        $this->requestAsBrowser('POST', '/api/ai/listing-fields', $brief + ['property_id' => $private->id])->assertNotFound();
        $this->assertSame([], $this->transfers);
        $this->requestAsBrowser('POST', '/api/ai/listing-fields', $brief)->assertOk()
            ->assertJsonPath('data.fields.bedrooms', 3)->assertJsonPath('data.fields.price', 25000000);
        Http::assertSent(fn ($request) => $request['generationConfig']['responseFormat']['text']['schema'] === [
            'type' => 'object', 'additionalProperties' => false,
            'properties' => ['fields' => ['type' => 'object', 'additionalProperties' => true]], 'required' => ['fields'],
        ]);
    }

    #[DataProvider('failures')]
    public function test_each_provider_refusal_releases_the_feature_slot(string $feature, string $outcome): void
    {
        $first = Fixture::account(1);
        $this->property = Fixture::property(Fixture::account(2));
        if ($feature === 'semantic_search') Fixture::index($this->property);
        $this->login($first);
        $this->grant(self::PURPOSES[$feature]);
        $this->provider = $outcome;
        $result = $this->feature($feature, 1)->assertDontSee(Fixture::CONTACT)->assertDontSee('synthetic timeout');
        if ($outcome === '429') {
            $result->assertTooManyRequests()->assertHeader('Retry-After', '3')->assertJsonPath('code', 'ai_unavailable');
        } elseif ($feature === 'semantic_search') {
            $result->assertOk()->assertJsonPath('meta.vector_status', 'unavailable');
        } else {
            $result->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        }
        $this->assertSame(0, $this->completed($first, $feature));
        $this->requestAsBrowser('GET', '/api/properties')->assertOk();
        if ($outcome !== '429') {
            $this->provider = 'ok';
            $this->feature($feature, 1)->assertOk();
            $this->assertSame(1, $this->completed($first, $feature));
        }
    }

    public static function failures(): iterable
    {
        foreach (self::PURPOSES as $feature => $purpose) {
            foreach (['400', '429', '503', 'timeout', 'invalid'] as $error) yield "$feature $error" => [$feature, $error];
        }
    }

    #[DataProvider('invalidProviderShapes')]
    public function test_structured_provider_results_reject_unknown_fields_and_impostor_lists(string $feature, array $answer): void
    {
        $first = Fixture::account(1);
        $this->property = Fixture::property(Fixture::account(2));
        $this->login($first);
        $this->grant(self::PURPOSES[$feature]);
        $this->provider = $answer;
        $this->feature($feature, 1)->assertServiceUnavailable()->assertJsonPath('code', 'ai_unavailable');
        $this->assertSame(0, $this->completed($first, $feature));
        $this->provider = 'ok';
        $this->feature($feature, 1)->assertOk();
    }

    public static function invalidProviderShapes(): iterable
    {
        yield 'listing private field' => ['listing_assistant', ['fields' => ['contact_phone' => '+967770000999']]];
        yield 'listing type coercion' => ['listing_assistant', ['fields' => ['bedrooms' => '3']]];
        yield 'listing nested list shape' => ['listing_assistant', ['fields' => ['units_per_floor' => (object) [3]]]];
        yield 'description object as list' => ['listing_description', ['detail_order' => (object) [0, 1, 2]]];
        yield 'question object as list' => ['property_question', ['keys' => (object) ['address'], 'quote' => '']];
    }

    private function feature(string $feature, int $turn, bool $prepare = false): TestResponse
    {
        [$path, $body] = match ($feature) {
            'smart_search' => ['/api/ai/search', ['message' => "أريد شقة هادئة فيها ثلاث غرف قرب الحديقة $turn",
                'filters' => ['purpose' => 'sale', 'max_price' => 100000], 'revision' => $turn]],
            'semantic_search' => ['/api/ai/property-matches', ['query' => "شقة هادئة قرب الحديقة $turn", 'filters' => [], 'mode' => 'semantic']],
            'voice_transcription' => ['/api/ai/transcribe', ['audio' => $this->wave($turn)]],
            'listing_assistant' => [$prepare ? '/api/ai/listing-draft' : '/api/ai/listing-fields',
                ['mode' => 'prepare', 'message' => "شقة للبيع فيها ثلاث غرف وموقف $turn ".Fixture::CONTACT,
                    'facts' => ['type' => 'apartment', 'parking_spaces' => 2, 'section_elevator' => false]]],
            'listing_description' => ['/api/ai/listing-description', ['facts' => [],
                'description' => "شرفة واسعة $turn. حديقة مشتركة. ".Fixture::CONTACT]],
            'property_question' => ["/api/properties/{$this->property->id}/ask", ['question' => "هل الشقة فيها شرفة {$turn}؟"]],
        };
        return $this->requestAsBrowser('POST', $path, $body, ['X-Aqari-AI-Operation' => sprintf('%032x', $turn)]);
    }

    private function wave(int $turn): UploadedFile
    {
        $samples = str_repeat(pack('v', $turn), 160);
        $bytes = 'RIFF'.pack('V', strlen($samples) + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16)
            .'data'.pack('V', strlen($samples)).$samples;
        return UploadedFile::fake()->createWithContent('fixture.wav', $bytes);
    }

    private function completed(User $user, string $feature): int
    {
        $scope = hash_hmac('sha256', "ai-feature-v1:$feature:".$user->id, config('app.key'));
        $rows = json_decode(DB::table('ai_feature_usage')->where('scope_key', $scope)->value('operations') ?? '[]', true);
        return count(array_filter($rows, fn (array $entry) => isset($entry['completed_at'])
            && $entry['day'] === now('Asia/Aden')->toDateString()));
    }

    private function login(User $user): void
    {
        $bearer = $this->requestAsBrowser('POST', '/api/auth/login', ['login' => $user->email, 'password' => Fixture::PASSWORD])
            ->assertOk()->json('data.token');
        $session = $this->requestAsBrowser('POST', '/api/auth/web-session', [], ['Authorization' => 'Bearer '.$bearer])
            ->assertOk()->assertJsonPath('data.web_session.transport', 'http_only_cookie')->assertJsonMissingPath('data.token');
        $this->cookie = collect($session->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === WebSessionService::COOKIE_NAME)->getValue();
        $this->csrf = $session->json('data.web_session.csrf_token');
    }

    private function decision(string $choice): array
    {
        return ['decision' => $choice, 'version' => Fixture::VERSION, 'sha256' => Fixture::document('ai')['sha256']];
    }

    private function grant(string $purpose): void
    {
        $this->requestAsBrowser('PUT', '/api/ai/privacy/'.$purpose, $this->decision('accepted'))->assertOk();
    }

    private function requestAsBrowser(string $method, string $path, array $body = [], array $headers = []): TestResponse
    {
        $this->flushHeaders();
        $this->defaultCookies = $this->unencryptedCookies = [];
        if ($this->cookie !== null) $this->withUnencryptedCookie(WebSessionService::COOKIE_NAME, $this->cookie);
        $this->withCredentials();
        $headers += ['Origin' => self::ORIGIN, 'Accept' => 'application/json'];
        if ($this->csrf !== null) $headers += [WebSessionService::CSRF_HEADER => $this->csrf];
        if (($body['audio'] ?? null) instanceof UploadedFile) return $this->post(self::ORIGIN.$path, $body, $headers);
        return $this->json($method, self::ORIGIN.$path, $body, $headers);
    }
}
