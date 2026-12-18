<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\SupportCaseMessage;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\GeminiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SyntheticGeminiAccess;
use Tests\TestCase;

class SupportAssistantQualityApiTest extends TestCase
{
    use SyntheticGeminiAccess;
    use RefreshDatabase;

    public function test_commission_split_uses_the_amount_and_rate_referenced_in_followups(): void
    {
        config(['gemini.enabled' => false]);
        [, $headers] = $this->account();
        $opened = $this->open($headers, 'طيب كيف احسب سعي اذا كان سعر العقار ستين مليون وانا اريد السعي حقي يكون 4% كم يكون الاجمالي الصافي لي وكم تاخذون انتم');
        $case = $opened->json('data.id');

        $this->assertSplit($opened, '2,400,000', '10', '240,000', '2,160,000');
        foreach (['يعني كم يكون حصتي انا', 'شوووف وش سألتك قبل شوي', 'طيب انا ارسلت لك النسبه والسعر سابقا'] as $question) {
            $this->assertSplit($this->followUp($headers, $case, $question), '2,400,000', '10', '240,000', '2,160,000');
        }
        $this->assertSplit($this->followUp($headers, $case, 'طيب كم حصتي إذا خليت النسبة 5%؟'), '3,000,000', '10', '300,000', '2,700,000');
        $this->assertSplit($this->followUp($headers, $case, 'طيب كم حصتي إذا صار السعر 50 مليون والنسبة 4%؟'), '2,000,000', '10', '200,000', '1,800,000');
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $case]);

        $this->followUp($headers, $case, 'كيف أبلغ عن إعلان؟');
        $this->assertStringNotContainsString('1,800,000', $this->latestBody($this->followUp($headers, $case, 'كم حصتي؟')));
        $this->assertStringNotContainsString('60,000,000', $this->latestBody($this->open($headers, 'كم حصتي من السعي؟')));
    }

    public function test_commission_split_uses_the_zero_rate_fallback_and_clarifies_the_purpose_for_larger_rates(): void
    {
        config(['gemini.enabled' => false]);
        [, $headers] = $this->account();
        $zero = $this->open($headers, 'سعي الإيجار ٠٪ على إيجار شهر واحد 200,000. كم حصتي وكم تأخذون؟');
        $this->assertSplit($zero, '40,000', '100', '40,000', '0');
        $this->assertStringContainsString('يستحق للمنصة 20% على المستأجر', $this->latestBody($zero));

        $ambiguousZero = $this->open($headers, 'كم حصتي من السعي إذا المبلغ مليون والنسبة 0%؟');
        $this->assertSame('هل تقصد السعي في صفقة بيع أم إيجار؟', $this->latestBody($ambiguousZero));

        $opened = $this->open($headers, 'كم حصتي من السعي إذا المبلغ مليون والنسبة 20%؟');
        $this->assertSame('هل تقصد السعي في صفقة بيع أم إيجار؟', $this->latestBody($opened));
        $rent = $this->followUp($headers, $opened->json('data.id'), 'إيجار');
        $this->assertSplit($rent, '200,000', '10', '20,000', '180,000');
        $this->assertStringContainsString('إيجار شهر واحد', $this->latestBody($rent));
    }

    public function test_commission_split_does_not_reuse_an_amount_when_the_user_changes_it_ambiguously(): void
    {
        config(['gemini.enabled' => false]);
        [, $headers] = $this->account();
        $started = $this->open($headers, 'كم حصتي من سعي بيع عقار سعره ستين مليون ريال يمني بنسبة 4%؟');
        $case = $started->json('data.id');
        $this->assertSplit($started, '2,400,000', '10', '240,000', '2,160,000');

        $ambiguous = $this->followUp($headers, $case, 'طيب كم حصتي إذا صار السعر ٥٠ مليون ريال يمني أو ٥٠ ألف دولار؟');
        $this->assertSame('اذكر مبلغ البيع أو إيجار شهر واحد بعملة واحدة حتى أحسب حصتك.', $this->latestBody($ambiguous));
        $corrected = $this->followUp($headers, $case, '٥٠ ألف دولار');
        $this->assertSplit($corrected, '2,000', '10', '200', '1,800');
        $this->assertStringContainsString('بعملة السعر (دولار)', $this->latestBody($corrected));

        $converted = $this->followUp($headers, $case, 'وكم حصتي بالريال اليمني؟');
        $this->assertSame('اذكر مبلغ البيع أو إيجار شهر واحد بعملة واحدة حتى أحسب حصتك.', $this->latestBody($converted));
    }

    public function test_listing_specific_split_honors_stored_fixed_terms_and_is_private(): void
    {
        config(['gemini.enabled' => false]);
        [$owner, $ownerHeaders] = $this->account();
        [, $otherHeaders] = $this->account();
        $listing = Property::query()->create([
            'user_id' => $owner->id, 'title' => 'إعلان تجريبي', 'type' => 'apartment', 'purpose' => 'sale',
            'price' => 60000000, 'currency' => 'YER', 'latitude' => 15.35, 'longitude' => 44.19,
            'address' => 'صنعاء', 'status' => 'draft', 'review_status' => 'draft',
        ]);
        $term = PropertySaiTerm::query()->create([
            'property_id' => $listing->id, 'version' => 1, 'sai_policy_version' => 1, 'advertiser_type' => 'broker',
            'purpose' => 'sale', 'source_mode' => 'broker_custom', 'sai_rate_percent' => 0,
            'sai_amount_type' => 'fixed', 'fixed_sai_amount' => 1230000, 'fixed_sai_currency' => 'YER',
            'payer' => 'buyer', 'calculation_basis' => 'final_sale_value', 'platform_share_percent' => 20,
            'broker_share_percent' => 80, 'platform_terms_status' => 'accepted',
        ]);
        $listing->forceFill(['current_sai_term_id' => $term->id])->save();

        $question = 'كم حصتي من سعي إعلان رقم '.$listing->id.'؟';
        $this->assertSplit($this->open($ownerHeaders, $question), '1,230,000', '20', '246,000', '984,000');
        $outsider = $this->latestBody($this->open($otherHeaders, $question));
        $this->assertStringContainsString('تعذّر العثور على هذا الإعلان في حسابك', $outsider);
        $this->assertStringNotContainsString('1,230,000', $outsider);
    }

    public function test_modern_listing_estimate_uses_the_public_fallback_and_leaves_the_term_frozen(): void
    {
        config(['gemini.enabled' => false]);
        [$owner, $headers] = $this->account();
        $listing = Property::query()->create([
            'user_id'=>$owner->id, 'title'=>'إيجار تجريبي', 'type'=>'apartment', 'purpose'=>'rent',
            'price'=>100000, 'monthly_rent'=>100000, 'rental_term_months'=>12, 'advance_months'=>1,
            'currency'=>'YER', 'latitude'=>15.35, 'longitude'=>44.19, 'status'=>'draft', 'review_status'=>'draft',
        ]);
        $term = PropertySaiTerm::query()->create([
            'property_id'=>$listing->id, 'version'=>1, 'sai_policy_version'=>2, 'advertiser_type'=>'broker',
            'purpose'=>'rent', 'source_mode'=>'platform_fallback', 'sai_rate_percent'=>0.5,
            'sai_amount_type'=>'percentage', 'payer'=>'broker', 'calculation_basis'=>'first_month_rent',
            'platform_share_percent'=>100,'broker_share_percent'=>0,'platform_terms_status'=>'not_required',
        ]);
        $listing->forceFill(['current_sai_term_id'=>$term->id])->save();

        $answer = $this->open($headers, 'كم حصتي من سعي إعلان رقم '.$listing->id.'؟');
        $this->assertSplit($answer, '20,000', '100', '20,000', '0');
        $this->assertDatabaseHas('property_sai_terms', ['id'=>$term->id, 'sai_rate_percent'=>0.5]);
    }

    public function test_provider_receives_recent_public_context_and_verified_app_policy(): void
    {
        config([
            'gemini.enabled' => true,
            'gemini.private_support_text' => true,
            'gemini.private_support_images' => true,
            'gemini.key' => 'test-only',
            'gemini.model' => 'gemini-fixture',
            'gemini.support_model' => 'gemini-3.8-flash',
            'gemini.support_thinking_level' => 'medium',
            'gemini.daily_limit' => 20,
        ]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode([
                'state' => 'answer', 'body' => 'راجع موعد المعاينة من المحادثة.', 'topic' => 'messages',
            ])]]]]],
        ])]);
        [, $headers] = $this->account();
        $opened = $this->open($headers, 'كيف أطلب معاينة؟');
        $case = $opened->json('data.id');
        foreach (['كيف أبلغ عن إعلان؟', 'كيف أحدد موقع العقار؟', 'كيف أبحث عن عقار؟'] as $question) {
            $this->followUp($headers, $case, $question);
        }
        SupportCaseMessage::query()->create([
            'support_case_id' => $case, 'actor_role' => 'assistant', 'body' => 'private-case-marker',
            'actor_name_snapshot' => 'test', 'is_internal' => true, 'created_at' => now(),
        ]);
        $reply = $this->followUp($headers, $case, 'وإذا الموعد المقترح ما يناسبني؟');
        $this->assertSame('راجع موعد المعاينة من المحادثة.', $this->latestBody($reply));
        Http::assertSentCount(1);
        $request = Http::recorded()->first()[0];
        $this->assertStringEndsWith('/gemini-3.8-flash:generateContent', $request->url());
        $this->assertSame('MEDIUM', data_get($request->data(), 'generationConfig.thinkingConfig.thinkingLevel'));
        $this->assertSame(4096, data_get($request->data(), 'generationConfig.maxOutputTokens'));
        $input = json_decode(data_get($request->data(), 'contents.0.parts.0.text'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['requester', 'كيف أطلب معاينة؟'], $input['conversation'][0]);
        $this->assertCount(8, $input['conversation']);
        $this->assertStringNotContainsString('private-case-marker', json_encode($input));
        $this->assertSame('إيجار شهر واحد', $input['sai_policy']['rent']['percentage_basis']);
        $this->assertSame(0.5, $input['sai_policy']['sale']['zero_fallback_rate_percent']);
        $this->assertSame(10, $input['sai_policy']['sale']['professional_platform_share_percent']);

        app(GeminiClient::class)->object('Extract a title.', ['title' => 'Fixture'], [
            'type' => 'object', 'properties' => ['title' => ['type' => 'string']],
        ]);
        $otherFeature = Http::recorded()->last()[0];
        $this->assertStringEndsWith('/gemini-fixture:generateContent', $otherFeature->url());
        $this->assertSame(1000, data_get($otherFeature->data(), 'generationConfig.maxOutputTokens'));
        $this->assertNull(data_get($otherFeature->data(), 'generationConfig.thinkingConfig'));
    }

    private function account(): array
    {
        $user = User::factory()->create(['account_status' => 'active', 'phone_verified_at' => now()]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->firstOrFail()->id);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'test')['plain_text_token'];

        return [$user, ['Authorization' => 'Bearer '.$token]];
    }

    private function open(array $headers, string $body): TestResponse
    {
        return $this->postJson('/api/support/interactions', [
            'channel' => 'assistant', 'body' => $body, 'client_key' => (string) Str::uuid(),
        ], $headers)->assertCreated()->assertJsonPath('data.channel', 'assistant');
    }

    private function followUp(array $headers, int $case, string $body): TestResponse
    {
        return $this->postJson("/api/support/cases/$case/messages", ['body' => $body], $headers)
            ->assertOk()->assertJsonPath('data.channel', 'assistant');
    }

    private function latestBody(TestResponse $response): string
    {
        $this->assertSame('assistant', array_last($response->json('data.messages'))['actor_role']);

        return array_last($response->json('data.messages'))['body'];
    }

    private function assertSplit(TestResponse $response, string $total, string $percent, string $platform, string $net): void
    {
        $body = $this->latestBody($response);
        $this->assertStringContainsString('إجمالي السعي: '.$total, $body);
        $this->assertStringContainsString('حصة المنصة ('.$percent.'% من السعي): '.$platform, $body);
        $this->assertStringContainsString('صافي حصتك كناشر الإعلان: '.$net, $body);
    }
}
