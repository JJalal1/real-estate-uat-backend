<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\AiProviderAccess;
use App\Services\ApiTokenService;
use App\Services\GeminiClient;
use App\Services\SupportHelpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_cloud_worker_uses_the_explicit_listing_owner_without_looking_up_oauth_as_a_laravel_token(): void
    {
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $disclosure = [
            'key' => 'ai', 'locale' => 'ar', 'version' => 'worker-test',
            'effective_at' => '2026-01-01T00:00:00+03:00', 'approval_reference' => 'test-policy',
            'text' => 'إفصاح اصطناعي للفهرسة', 'sha256' => hash('sha256', 'إفصاح اصطناعي للفهرسة'),
        ];
        config([
            'cloud_events.worker_only' => true,
            'ai_access.private_enabled' => true, 'ai_access.eligibility_approval' => 'test-cohort', 'ai_access.regions' => 'YE',
            'legal_documents.origin' => 'https://example.test', 'legal_documents.catalog' => [$disclosure],
        ]);
        DB::table('ai_review_eligibilities')->insert([
            'user_id' => $owner->id, 'approval_reference' => 'test-cohort', 'region_code' => 'YE',
            'adult_verified_at' => now()->subHour(), 'expires_at' => now()->addHour(),
        ]);
        DB::table('ai_transfer_decisions')->insert([
            'user_id' => $owner->id, 'purpose' => 'listing_index', 'decision' => 'accepted',
            'version' => $disclosure['version'], 'document_sha256' => $disclosure['sha256'], 'decided_at' => now(),
        ]);
        $this->app->instance('request', Request::create('/api/internal/cloud-events', 'POST', server: [
            'HTTP_AUTHORIZATION' => 'Bearer synthetic-service-identity',
        ]));
        $this->mock(ApiTokenService::class)->shouldNotReceive('authenticate');
        Http::preventStrayRequests();

        $access = app(AiProviderAccess::class);
        $this->assertSame([$owner->id], $access->authorizeTransfer(['listing_index'], [$owner->id]));
        $this->expectException(HttpResponseException::class);
        $access->authorizeTransfer(['listing_index']);
    }

    public function test_eligibility_consent_version_reporting_and_withdrawal_use_distinct_account_bound_records(): void
    {
        $user = User::factory()->create(['account_status'=>User::STATUS_ACTIVE, 'phone_verified_at'=>now()]);
        $other = User::factory()->create(['account_status'=>User::STATUS_ACTIVE, 'phone_verified_at'=>now()]);
        $listing = Property::query()->create([
            'user_id'=>$other->id,'title'=>'إعلان اختبار','description'=>'وصف اختباري دون سعر منشور',
            'purpose'=>'sale','type'=>'apartment','price'=>10,'currency'=>'YER','address'=>'إب',
            'latitude'=>14,'longitude'=>44,'status'=>'published','availability_status'=>'available',
            'review_status'=>'approved','published_at'=>now(),
        ]);
        $answerPath = "/api/properties/{$listing->id}/ask";
        $input = ['question'=>'أين تقع الشقة؟'];
        $version = [
            'key'=>'ai', 'version'=>'fixture1','locale'=>'ar','effective_at'=>'2026-01-01T00:00:00+03:00',
            'approval_reference'=>'test-policy', 'text'=>'اختبار إرسال مستقل إلى Gemini',
            'sha256'=>hash('sha256','اختبار إرسال مستقل إلى Gemini'),
        ];
        config([
            'app.key'=>'synthetic-quota-scope',
            'gemini.enabled'=>true,'gemini.key'=>'synthetic-aisuite',
            'ai_access.private_enabled'=>true,'ai_access.eligibility_approval'=>'test-cohort','ai_access.regions'=>'YE',
            'legal_documents.origin'=>'https://example.test','legal_documents.catalog'=>[$version],
        ]);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*'=>Http::response(['candidates'=>[
            ['content'=>['parts'=>[['text'=>'{"keys":[],"quote":"invented availability 9999999"}']]]],
        ]])]);
        $this->postJson($answerPath, $input)->assertServiceUnavailable()->assertJsonPath('code', 'ai_policy_unavailable');
        $this->getJson('/api/properties')->assertOk();
        $token = app(ApiTokenService::class)->issue($user, request())['plain_text_token'];
        $otherToken = app(ApiTokenService::class)->issue($other, request())['plain_text_token'];
        $this->withToken($token)->postJson($answerPath, $input)->assertServiceUnavailable();
        $this->assertDatabaseCount('ai_answer_receipts', 0);
        $this->assertDatabaseCount('ai_feature_usage', 0);
        Http::assertNothingSent();
        DB::table('ai_review_eligibilities')->insert([
            'user_id'=>$user->id,'region_code'=>'YE','approval_reference'=>'test-cohort',
            'adult_verified_at'=>now()->subHour(),'expires_at'=>now()->addHour(),
        ]);
        $this->postJson($answerPath, $input)->assertStatus(428)
            ->assertJsonPath('code', 'ai_consent_required')
            ->assertJsonPath('consent.purpose', 'property_question')
            ->assertJsonPath('consent.document.version', $version['version'])
            ->assertJsonPath('consent.document.sha256', $version['sha256']);
        $decision = ['decision'=>'accepted','version'=>$version['version'],'sha256'=>$version['sha256']];
        $this->putJson('/api/ai/privacy/voice', $decision)->assertOk();
        $this->postJson($answerPath, $input)->assertStatus(428);
        Http::assertNothingSent();
        $path = '/api/ai/privacy/property_question';
        $this->putJson($path, array_replace($decision, ['version'=>'old']))->assertConflict();
        $this->putJson($path, array_replace($decision, ['sha256'=>str_repeat('0', 64)]))->assertConflict();
        $this->assertDatabaseCount('ai_feature_usage', 0);
        Http::assertNothingSent();
        $this->putJson($path, $decision)->assertOk();
        $payload = $this->postJson($answerPath, $input)->assertOk()->assertJsonPath('data.not_mentioned', true)
            ->assertDontSee('9999999')->json('data');
        $this->assertDatabaseCount('ai_feature_usage', 1);
        $report = '/api/ai/feedback/'.$payload['ai_receipt'];
        $this->withToken($otherToken)->postJson($report,['reason'=>'incorrect'])->assertNotFound();
        $reference = $this->withToken($token)->postJson($report,['reason'=>'incorrect'])->assertOk()->json('data.reference');
        $this->postJson($report,['reason'=>'unsafe'])->assertOk()->assertJsonPath('data.reference',$reference);
        $this->assertDatabaseCount('support_cases', 1);
        $this->assertDatabaseHas('support_cases',['reason_code'=>'ai_answer','reference'=>$reference]);
        $this->putJson($path, ['decision'=>'revoked'])->assertOk();
        $this->postJson($answerPath, $input)->assertStatus(428);
        Http::assertSentCount(1);
    }

    public function test_support_and_background_images_obey_their_own_grants_and_revocations(): void
    {
        $actor = User::factory()->create(['account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now()]);
        $other = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $document = [
            'key' => 'ai', 'version' => 'synthetic-media', 'locale' => 'ar',
            'effective_at' => '2026-01-01T00:00:00+03:00', 'approval_reference' => 'synthetic-test',
            'text' => 'إفصاح اختبار', 'sha256' => hash('sha256', 'إفصاح اختبار'),
        ];
        config([
            'gemini.enabled' => true, 'gemini.key' => 'synthetic-provider',
            'ai_access.private_enabled' => true, 'ai_access.eligibility_approval' => 'synthetic-cohort',
            'ai_access.regions' => 'YE', 'legal_documents.origin' => 'https://example.test',
            'legal_documents.catalog' => [$document],
        ]);
        foreach ([$actor, $other] as $user) {
            DB::table('ai_review_eligibilities')->insert([
                'user_id' => $user->id, 'region_code' => 'YE', 'approval_reference' => 'synthetic-cohort',
                'adult_verified_at' => now()->subHour(), 'expires_at' => now()->addHour(),
            ]);
        }
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [[
            'finishReason' => 'STOP',
            'content' => ['parts' => [['text' => '{"state":"clarify","topic":"none","body":"جواب اصطناعي"}']]],
        ]]])]);

        $token = app(ApiTokenService::class)->issue($actor, request())['plain_text_token'];
        $this->withToken($token)->getJson('/api/ai/privacy')->assertOk()->assertJsonCount(8, 'data.purposes')
            ->assertJsonPath('data.document.url', 'https://example.test/legal/ai/synthetic-media')
            ->assertJsonStructure(['data' => ['purposes' => ['*' => ['key', 'label', 'disclosure', 'accepted', 'decision']]]]);
        $grant = ['decision' => 'accepted', 'version' => $document['version'], 'sha256' => $document['sha256']];
        $revoke = ['decision' => 'revoked'];
        $support = app(SupportHelpService::class);
        $this->assertNull($support->askModel($actor, 'سؤال دعم اصطناعي', []));
        $this->putJson('/api/ai/privacy/support_text', $grant)->assertOk();
        $this->assertNull($support->askModel($actor, 'رمز التحقق 123456', []));
        $this->assertNull($support->askModel($actor, 'مشكلة في الشاشة', [], 'synthetic-jpeg'));
        Http::assertNothingSent();

        $this->putJson('/api/ai/privacy/support_image', $grant)->assertOk();
        $this->assertNotNull($support->askModel($actor, 'مشكلة في الشاشة', [], 'synthetic-jpeg'));
        $this->putJson('/api/ai/privacy/support_image', $revoke)->assertOk();
        $this->assertNull($support->askModel($actor, 'لقطة أخرى', [], 'other-synthetic-jpeg'));
        $this->assertNotNull($support->askModel($actor, 'سؤال نصي آخر', []));
        $this->putJson('/api/ai/privacy/support_text', $revoke)->assertOk();
        $this->assertNull($support->askModel($actor, 'سؤال بعد السحب', []));

        $this->putJson('/api/ai/privacy/duplicate_image', $grant)->assertOk();
        $client = app(GeminiClient::class);
        try {
            $client->forSubjects([$actor->id, $other->id],
                fn () => $client->comparePhotos('Compare fixtures', [], [], 'first-jpeg', 'second-jpeg'));
            $this->fail('Both advertisers must grant the background image purpose.');
        } catch (HttpResponseException $error) {
            $this->assertSame('ai_policy_unavailable', $error->getResponse()->getData(true)['code']);
        }
        Http::assertSentCount(2);
        $this->assertDatabaseCount('ai_feature_usage', 0);
    }
}
