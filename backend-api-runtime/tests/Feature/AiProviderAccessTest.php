<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderAccessTest extends TestCase
{
    use RefreshDatabase;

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
        Http::assertNothingSent();
        DB::table('ai_review_eligibilities')->insert([
            'user_id'=>$user->id,'region_code'=>'YE','approval_reference'=>'test-cohort',
            'adult_verified_at'=>now()->subHour(),'expires_at'=>now()->addHour(),
        ]);
        $this->postJson($answerPath, $input)->assertStatus(428)
            ->assertJsonPath('consent.purpose', 'property_question');
        $decision = ['decision'=>'accepted','version'=>$version['version'],'sha256'=>$version['sha256']];
        $this->putJson('/api/ai/privacy/voice', $decision)->assertOk();
        $this->postJson($answerPath, $input)->assertStatus(428);
        Http::assertNothingSent();
        $path = '/api/ai/privacy/property_question';
        $this->putJson($path, array_replace($decision, ['version'=>'old']))->assertConflict();
        $this->putJson($path, $decision)->assertOk();
        $payload = $this->postJson($answerPath, $input)->assertOk()->assertJsonPath('data.not_mentioned', true)
            ->assertDontSee('9999999')->json('data');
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
}
