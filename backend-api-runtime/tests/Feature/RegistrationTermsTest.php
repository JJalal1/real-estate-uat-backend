<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RegistrationTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegistrationTermsTest extends TestCase
{
    use RefreshDatabase;

    public function test_signup_requires_the_current_decision_and_persists_receipt_only_after_proof(): void
    {
        config(['legal_documents.registration_required' => true, 'legal_documents.origin' => 'https://example.test']);
        $this->getJson('/api/auth/registration-terms')->assertServiceUnavailable();
        $this->catalog('v1');
        $policy = $this->getJson('/api/auth/registration-terms')->assertOk()->json('data');
        $start = ['intent' => 'continue', 'phone' => '+967700018701', 'name' => 'اسم تجريبي للتسجيل فقط'];
        $decision = ['terms_id' => $policy['id'], 'terms_locale' => 'ar', 'terms_accepted' => true, 'age_confirmed' => true];

        $this->postJson('/api/auth/whatsapp/start', $start)->assertUnprocessable()->assertJsonPath('code', 'registration_terms_required');
        $this->assertDatabaseMissing('users', ['phone' => $start['phone']]);
        $code = $this->postJson('/api/auth/whatsapp/start', $start + $decision)->assertOk()->json('data.debug_code');
        $this->assertDatabaseCount('ugc_policy_acceptances', 0);

        $this->catalog('v2');
        $verify = ['phone' => $start['phone'], 'name' => $start['name'], 'code' => $code];
        $this->postJson('/api/auth/whatsapp/verify', $verify + $decision)->assertConflict()->assertJsonPath('code', 'registration_terms_changed');
        $decision['terms_id'] = $this->getJson('/api/auth/registration-terms')->assertOk()->json('data.id');
        $this->postJson('/api/auth/whatsapp/verify', $verify + $decision)->assertOk();

        $receipt = DB::table('ugc_policy_acceptances')->sole();
        $stored = json_decode($receipt->policy, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('registration_terms', $stored['kind']);
        $this->assertSame('v2', $stored['version']);
        $this->assertSame('ar', $stored['locale']);
        $this->assertSame(hash('sha256', 'نص terms v2'), $stored['sha256']);
        $this->assertNotNull($receipt->accepted_at);

        $existing = User::query()->where('phone', $start['phone'])->firstOrFail();
        $this->travel(2)->minutes();
        $code = $this->postJson('/api/auth/whatsapp/start', ['intent' => 'login', 'phone' => $existing->phone])->assertOk()->json('data.debug_code');
        $this->postJson('/api/auth/whatsapp/verify', ['phone' => $existing->phone, 'code' => $code])->assertOk();
        $this->assertDatabaseCount('ugc_policy_acceptances', 1);
    }

    public function test_regional_english_locale_preserves_the_same_approved_terms_during_acceptance(): void
    {
        config(['legal_documents.registration_required' => true, 'legal_documents.origin' => 'https://example.test']);
        $this->catalog('v1');
        $rows = config('legal_documents.catalog');
        $translation = 'Synthetic English terms.';
        $rows[] = array_replace($rows[0], ['locale' => 'en-US', 'text' => $translation, 'sha256' => hash('sha256', $translation)]);
        config(['legal_documents.catalog' => $rows]);
        $policy = $this->getJson('/api/auth/registration-terms?locale=en')->assertOk()
            ->assertJsonPath('data.locale', 'en-US')->json('data');

        $request = Request::create('/', 'POST', [
            'terms_id' => $policy['id'], 'terms_locale' => 'en-US', 'terms_accepted' => true, 'age_confirmed' => true,
        ]);
        $this->assertSame($policy, app(RegistrationTerms::class)->requireDecision($request));
    }

    private function catalog(string $version): void
    {
        config(['legal_documents.catalog' => array_map(static function (string $key) use ($version): array {
            $text = "نص $key $version";

            return [
                'key' => $key, 'version' => $version, 'locale' => 'ar',
                'effective_at' => '2026-01-01T00:00:00+03:00', 'approval_reference' => 'synthetic-review',
                'text' => $text, 'sha256' => hash('sha256', $text),
            ];
        }, ['terms', 'privacy'])]);
    }
}
