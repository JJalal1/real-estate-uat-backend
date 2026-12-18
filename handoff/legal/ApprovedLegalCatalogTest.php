<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ApprovedLegalCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const APPROVAL = 'https://github.com/JJalal1/real-estate-uat-backend/pull/286#issuecomment-7853849904';
    private const APPROVED_AT = '2026-12-19T00:28:35+03:00';
    private const CATALOG = __DIR__.'/AQARI_LEGAL_CATALOG.json';
    private const ARCHIVE = __DIR__.'/archive/AQARI_LEGAL_CATALOG.v1.0.0.json';
    private const NEW_HASHES = [
        'terms' => 'f43d30adee93f5cac8624795e3110e05542b8be760800ba5754d405ef06316b3',
        'privacy' => 'fe17dc1ff5df04eba5d1e80e2c816a55070dda64d4886a60ac4eaf598125f140',
        'ugc' => 'ae7ec4f73190c87510093f20f3d89e79d3a8227a0c4d8d77b9df19599a3af0db',
        'deletion' => 'd627b8d44d435db19950985c4377f22225dc96d58068205a99b9a9840e5b5014',
        'about' => '1bdaceaf442216fd8729653129cf6ff35f12692c9e4f0e8c107c3a167250325d',
    ];

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::APPROVED_AT));
        $env = Env::getRepository();
        $name = 'AQARI_LEGAL_CATALOG_FILE';
        $previous = $env->get($name);
        $env->set($name, self::CATALOG);
        try {
            $fileConfig = require config_path('legal_documents.php');
        } finally {
            if ($previous === null) {
                $env->clear($name);
            } else {
                $env->set($name, $previous);
            }
        }

        $this->assertSame(file_get_contents(self::CATALOG), $fileConfig['catalog']);
        config(['legal_documents' => array_replace($fileConfig, [
            'origin' => 'https://aqariye.com', 'registration_required' => true, 'use_for_ugc' => true,
        ]), 'gemini.enabled' => false, 'gemini.key' => '']);
        Http::preventStrayRequests();
        Http::fake([]);
    }

    public function test_approved_texts_are_pinned_and_only_the_original_archive_is_served_before_scheduling(): void
    {
        $this->assertSame('ac186580affc49db054fb1e3769b3565286b83c050fe2ba6a854f10b2a6f00d6', hash_file('sha256', self::ARCHIVE));
        $this->assertSame('47ab62faf6e2a8e130280b06fd6af37af0f22b7c17d55e4c4936b9262e80dad1', hash_file(
            'sha256', __DIR__.'/archive/AQARI_10_POLICIES_WITH_ZOHO_CONTACT_20261218.zip',
        ));
        $archive = json_decode(file_get_contents(self::ARCHIVE), true, flags: JSON_THROW_ON_ERROR);
        $rows = $this->rows();
        $this->assertCount(15, $rows);
        $this->assertCount(10, $archive);
        $this->assertSame($archive, array_slice($rows, 0, 10));
        $release = array_column(array_slice($rows, 10), null, 'key');
        $this->assertSame(self::NEW_HASHES, array_column($release, 'sha256', 'key'));
        $this->assertSame(array_column($archive, 'text', 'key')['ugc'], $release['ugc']['text']);

        $this->get('/legal')->assertOk()->assertSee('lang="ar" dir="rtl"', false);
        $this->getJson('/api/legal-documents')->assertOk()->assertJsonCount(10, 'data')->assertJsonCount(10, 'archive');
        foreach ($archive as $row) {
            $this->assertSame('v1.0.0', $row['version']);
            $this->assertSame($row['sha256'], hash('sha256', $row['text']));
            $this->getJson("/api/legal-documents/{$row['key']}/v1.0.0")->assertOk()
                ->assertJsonPath('data.text', $row['text'])->assertJsonPath('data.sha256', $row['sha256']);
        }
        foreach ($release as $key => $row) {
            $this->assertSame(['v1.0.1', 'ar', null, self::APPROVAL, self::APPROVED_AT], [
                $row['version'], $row['locale'], $row['effective_at'], $row['approval_reference'], $row['approved_at'],
            ]);
            $this->assertSame($row['sha256'], hash('sha256', $row['text']));
            $this->getJson("/api/legal-documents/$key/v1.0.1")->assertNotFound();
        }
    }

    public function test_rehearsal_renews_terms_and_publication_receipts_without_changing_ai_or_archive(): void
    {
        Storage::fake('public');
        $catalog = $this->rows();
        $original = array_column(array_slice($catalog, 0, 10), null, 'key');
        $this->usePublicationVersion($original['terms']);
        $oldTerms = $this->getJson('/api/auth/registration-terms')->assertOk()
            ->assertJsonPath('data.version', 'v1.0.0')->json('data.id');
        $oldPolicy = $this->getJson('/api/ugc-policy')->assertOk()
            ->assertJsonPath('data.policy.version', 'v1.0.0')->json('data.policy.id');

        [$owner, $headers] = $this->actor();
        [, $outsider] = $this->actor();
        $accept = '/api/account/ugc-policy/accept';
        $this->postJson($accept, ['policy_id' => $oldPolicy, 'accepted' => true], $headers)->assertOk();
        $listing = $this->post('/api/properties', [
            'title' => 'منزل اختبار الوثائق',
            'description' => 'وصف اصطناعي لبوابة نشر الإعلانات',
            'purpose' => 'sale', 'type' => 'house', 'price' => 60000000, 'currency' => 'YER',
            'area_m2' => 230, 'bedrooms' => 4, 'bathrooms' => 3, 'address' => 'صنعاء',
            'latitude' => 15.3694, 'longitude' => 44.191,
            'contact_phone' => '+967700000000', 'contact_whatsapp' => '+967700000000',
            'images' => [UploadedFile::fake()->image('home.jpg')],
        ], $headers)->assertCreated()->json('data.id');
        $submit = "/api/properties/$listing/submit";

        config([
            'ai_access.private_enabled' => true, 'ai_access.eligibility_approval' => 'isolated-catalog-review',
            'ai_access.regions' => 'YE',
        ]);
        DB::table('ai_review_eligibilities')->insert([
            'user_id' => $owner->id, 'approval_reference' => 'isolated-catalog-review', 'region_code' => 'YE',
            'adult_verified_at' => now()->subHour(), 'expires_at' => now()->addDay(),
        ]);
        $ai = $original['ai'];
        $priorAi = $this->putJson('/api/ai/privacy/search_text', [
            'decision' => 'accepted', 'version' => $ai['version'], 'sha256' => $ai['sha256'],
        ], $headers)->assertOk()->assertJsonPath('data.document.version', 'v1.0.0')
            ->assertJsonPath('data.document.sha256', $ai['sha256'])->json('data');
        $beforeFees = $this->getJson('/api/listing-sai-policy?purpose=sale', $headers)->assertOk()->json('data');

        // A scheduling rehearsal changes only in-memory test config and the test clock.
        $effective = now()->addMinute();
        $scheduled = array_map(static fn (array $row): array => $row['version'] === 'v1.0.1'
            ? array_replace($row, ['effective_at' => $effective->toIso8601String()])
            : $row, $catalog);
        config(['legal_documents.catalog' => $scheduled]);
        $this->getJson('/api/legal-documents/terms/v1.0.1')->assertNotFound();
        $this->travelTo($effective);
        $this->getJson('/api/ugc-policy')->assertServiceUnavailable();
        $after = array_column($scheduled, null, 'key');
        $this->usePublicationVersion($after['terms']);
        $newPolicy = $this->getJson('/api/ugc-policy')->assertOk()
            ->assertJsonPath('data.policy.effective_at', $effective->toIso8601String())
            ->assertJsonPath('data.policy.terms_sha256', self::NEW_HASHES['terms'])
            ->assertJsonPath('data.policy.rules_sha256', self::NEW_HASHES['ugc'])->json('data.policy.id');
        $this->assertNotSame($oldPolicy, $newPolicy);
        $this->postJson($submit, [], $headers)->assertStatus(428)->assertJsonPath('policy.id', $newPolicy);
        $this->postJson($accept, ['policy_id' => $oldPolicy, 'accepted' => true], $headers)->assertConflict();
        $this->postJson($accept, ['policy_id' => $newPolicy, 'accepted' => true], $headers)->assertOk()
            ->assertJsonPath('data.accepted', true);
        $this->assertDatabaseHas('ugc_policy_acceptances', [
            'user_id' => $owner->id, 'policy_id' => $newPolicy, 'approval_reference' => self::APPROVAL,
        ]);
        $this->getJson('/api/account/ugc-policy', $outsider)->assertOk()->assertJsonPath('data.accepted', false);
        $this->postJson($accept, ['policy_id' => $newPolicy, 'accepted' => true], $outsider)->assertOk();
        $this->postJson($submit, [], $outsider)->assertForbidden();
        $this->postJson($submit, [], $headers)->assertOk()->assertJsonPath('data.review_status', 'submitted');

        $this->getJson('/api/legal-documents')->assertOk()->assertJsonCount(10, 'data')->assertJsonCount(15, 'archive');
        foreach ($after as $key => $row) {
            $this->getJson("/api/legal-documents/$key/v1.0.0")->assertOk()
                ->assertJsonPath('data.sha256', $original[$key]['sha256']);
            if ($row['version'] === 'v1.0.1') {
                $this->getJson("/api/legal-documents/$key/v1.0.1")->assertOk()
                    ->assertJsonPath('data.text', $row['text'])->assertJsonPath('data.sha256', self::NEW_HASHES[$key]);
            }
        }
        $newTerms = $this->getJson('/api/auth/registration-terms')->assertOk()
            ->assertJsonPath('data.version', 'v1.0.1')->assertJsonPath('data.sha256', self::NEW_HASHES['terms'])
            ->assertJsonPath('data.privacy_url', 'https://aqariye.com/legal/privacy/v1.0.1')->json('data.id');
        $signup = ['intent' => 'continue', 'phone' => '+967700018701', 'name' => 'اسم تجريبي للتسجيل فقط'];
        $decision = ['terms_locale' => 'ar', 'terms_accepted' => true, 'age_confirmed' => true];
        $this->postJson('/api/auth/whatsapp/start', $signup + $decision + ['terms_id' => $oldTerms])
            ->assertConflict()->assertJsonPath('code', 'registration_terms_changed');
        $decision['terms_id'] = $newTerms;
        $otp = $this->postJson('/api/auth/whatsapp/start', $signup + $decision)->assertOk()->json('data.debug_code');
        $this->postJson('/api/auth/whatsapp/verify', $signup + $decision + ['code' => $otp])->assertOk();
        $this->assertDatabaseHas('ugc_policy_acceptances', ['policy_id' => $newTerms, 'approval_reference' => 'legal:terms/v1.0.1']);

        $this->assertSame($priorAi, $this->getJson('/api/ai/privacy', $headers)->assertOk()->json('data'));
        $this->assertSame($beforeFees, $this->getJson('/api/listing-sai-policy?purpose=sale', $headers)->assertOk()->json('data'));
        $this->assertDatabaseCount('ai_feature_usage', 0);
        Http::assertNothingSent();
    }

    private function rows(): array
    {
        return json_decode(file_get_contents(self::CATALOG), true, flags: JSON_THROW_ON_ERROR);
    }

    private function usePublicationVersion(array $terms): void
    {
        config([
            'ugc_policy.enabled' => true, 'ugc_policy.version' => $terms['version'], 'ugc_policy.locale' => $terms['locale'],
            'ugc_policy.effective_at' => $terms['effective_at'], 'ugc_policy.approval_reference' => $terms['approval_reference'],
        ]);
    }

    private function actor(): array
    {
        $user = User::factory()->create([
            'account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now(), 'profile_completed_at' => now(),
        ]);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'))['plain_text_token'];

        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json', 'X-Aqari-UGC' => '1']];
    }
}
