<?php

namespace Tests\Feature;

use App\Models\PostErasureFinancialClaim;
use App\Models\Property;
use App\Models\PropertyDealFinancialTerm;
use App\Models\PropertyPayment;
use App\Models\PropertyPaymentMethod;
use App\Models\PropertyPlatformReceivable;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\ApiTokenService;
use App\Services\PostErasureFinancialRights;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PostErasureFinancialRightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_verified_former_debtor_can_use_one_expiring_receivable_purpose(): void
    {
        [$debtor, $due, $receipt] = $this->erasedDebtor();
        [$otherDebtor, $otherDue, $otherReceipt] = $this->erasedDebtor();
        $rights = app(PostErasureFinancialRights::class);
        $decision = 'verified-fixture-'.Str::uuid();

        $this->assertHttp(404, fn () => $rights->issue($debtor->id, $receipt, $otherDue->id, $decision, 'payment', now()->addMinutes(10)));
        $this->assertHttp(404, fn () => $rights->issue($otherDebtor->id, $receipt, $due->id, $decision, 'payment', now()->addMinutes(10)));
        $this->assertHttp(422, fn () => $rights->issue($debtor->id, $receipt, $due->id, $decision, 'payment', now()->addHour()));
        $claim = $rights->issue($debtor->id, $receipt, $due->id, $decision, 'payment', now()->addMinutes(2));
        $this->assertSame($claim, $rights->issue($debtor->id, $receipt, $due->id, $decision, 'payment', now()->addMinutes(10)));
        $this->assertHttp(409, fn () => $rights->issue($debtor->id, $receipt, $due->id, $decision, 'dispute', now()->addMinutes(5)));
        $this->assertHttp(409, fn () => $rights->issue($otherDebtor->id, $otherReceipt, $otherDue->id, $decision, 'payment', now()->addMinutes(5)));
        $this->assertHttp(404, fn () => $rights->status($claim, $otherDebtor->id));
        $this->assertHttp(404, fn () => $rights->openDispute($claim, $debtor->id, 'Synthetic disputed subject.'));
        $this->getJson('/api/finance/receivables/'.$due->id.'?verification_reference='.$decision)->assertUnauthorized();
        $this->assertDatabaseCount('post_erasure_financial_claims', 1);
        $this->assertSame($due->reference, $rights->status($claim, $debtor->id)['reference']);
        $this->assertStringNotContainsString($decision, json_encode(PostErasureFinancialClaim::query()->firstOrFail(), JSON_THROW_ON_ERROR));
        $this->travel(3)->minutes();
        $this->assertHttp(410, fn () => $rights->status($claim, $debtor->id));

        $freshClaim = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'dispute', now()->addMinutes(5));
        $rights->revoke($freshClaim, $debtor->id);
        $this->assertHttp(410, fn () => $rights->openDispute($freshClaim, $debtor->id, 'Synthetic revoked subject.'));
        $this->assertDatabaseCount('property_financial_disputes', 0);
    }

    public function test_verified_proof_is_submitted_once_and_uses_the_existing_payment_review_without_reactivation(): void
    {
        [$debtor, $due, $receipt] = $this->erasedDebtor();
        $rights = app(PostErasureFinancialRights::class);
        $claim = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'payment', now()->addMinutes(5));
        $method = $this->method();
        $transfer = UploadedFile::fake()->image('synthetic-private.png');
        $request = Request::create('/synthetic-verification-adapter', 'POST');
        $result = $rights->submitPayment($claim, $debtor->id, $method->id, 100, $transfer, $request);
        $this->assertSame(['reference', 'status'], array_keys($result));
        $this->assertSame('proof_submitted', $result['status']);
        $this->assertSame($result, $rights->submitPayment($claim, $debtor->id, $method->id, 100, $transfer, $request));
        $this->assertHttp(409, fn () => $rights->submitPayment($claim, $debtor->id, $method->id, 101, $transfer, $request));
        $this->assertDatabaseCount('property_payments', 1);
        $payment = PropertyPayment::query()->sole();
        $this->assertDatabaseHas('support_tasks', ['source_type' => 'payment_review', 'source_id' => $payment->id]);
        $this->assertSame('payment-proof', $payment->proof_original_name);
        Storage::disk('local')->assertExists($payment->proof_path);
        Storage::disk('public')->assertMissing($payment->proof_path);
        $this->assertCount(1, Storage::disk('local')->allFiles('financial/payment-proofs'));
        $this->assertDatabaseCount('property_payment_allocations', 0);

        $secondClaim = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'payment', now()->addMinutes(5));
        $this->assertSame($result, $rights->submitPayment($secondClaim, $debtor->id, $method->id, 100, $transfer, $request));
        $this->assertCount(1, Storage::disk('local')->allFiles('financial/payment-proofs'));

        $reviewer = User::factory()->create(['account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now(), 'is_platform_owner' => true]);
        $reviewerToken = app(ApiTokenService::class)->issue($reviewer, $request)['plain_text_token'];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->withToken($reviewerToken)->postJson('/api/admin/finance/payments/'.$payment->id.'/review', ['decision' => 'confirm'])
                ->assertOk()->assertJsonPath('data.status', 'confirmed');
        }
        $this->assertDatabaseCount('property_payment_allocations', 1);
        $this->assertSame(100.0, $due->fresh()->amount_paid);
        $this->assertSame(User::STATUS_DELETED, $debtor->fresh()->account_status);
        $this->assertDatabaseMissing('api_tokens', ['user_id' => $debtor->id]);
        $this->assertDatabaseMissing('user_notifications', ['user_id' => $debtor->id]);

        $later = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'payment', now()->addMinutes(5));
        $this->assertSame(['reference' => $payment->reference, 'status' => 'confirmed'], $rights->status($later, $debtor->id)['payment']);
    }

    public function test_verified_dispute_is_listed_and_only_finance_can_resolve_it_without_erasing_other_rights(): void
    {
        [$debtor, $due, $receipt] = $this->erasedDebtor();
        $rights = app(PostErasureFinancialRights::class);
        $claim = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'dispute', now()->addMinutes(5));
        $reason = 'Synthetic discrepancy in the amount due.';
        $result = $rights->openDispute($claim, $debtor->id, $reason);
        $this->assertSame($result, $rights->openDispute($claim, $debtor->id, $reason));
        $this->assertHttp(409, fn () => $rights->openDispute($claim, $debtor->id, 'Different request using the same grant.'));
        $this->assertSame('disputed', $due->fresh()->status);
        $this->assertDatabaseCount('property_financial_disputes', 1);
        $disputeId = DB::table('property_financial_disputes')->value('id');

        $reviewer = User::factory()->create(['account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now(), 'is_platform_owner' => true]);
        $request = Request::create('/synthetic-verification-adapter', 'POST');
        $reviewerToken = app(ApiTokenService::class)->issue($reviewer, $request)['plain_text_token'];
        $pay = $rights->issue($debtor->id, $receipt, $due->id, 'verified-fixture-'.Str::uuid(), 'payment', now()->addMinutes(5));
        $rights->submitPayment($pay, $debtor->id, $this->method()->id, 100, UploadedFile::fake()->image('fixture.png'), $request);
        $payment = PropertyPayment::query()->sole();
        $this->withToken($reviewerToken)->postJson('/api/admin/finance/payments/'.$payment->id.'/review', ['decision' => 'confirm'])->assertOk();
        $this->assertSame('disputed', $due->fresh()->status);

        $detail = '/api/admin/finance/post-erasure-disputes/'.$disputeId;
        $url = $detail.'/resolution';
        $decision = ['decision' => 'resolved', 'resolution' => 'Verified amounts and documented outcome.'];
        $regular = User::factory()->create(['account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now()]);
        $regularToken = app(ApiTokenService::class)->issue($regular, $request)['plain_text_token'];
        $this->withToken($regularToken)->getJson($detail)->assertForbidden();
        $this->withToken($regularToken)->postJson($url, $decision)->assertForbidden();
        $this->withToken($reviewerToken)->getJson($detail)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.reason', $reason)->assertJsonPath('data.can_resolve', true)->assertDontSee($receipt);
        $this->withToken($reviewerToken)->getJson('/api/admin/finance/workspace?period=all')
            ->assertOk()->assertJsonPath('data.disputes.0.can_resolve', true)->assertJsonPath('data.disputes.0.post_erasure', true);
        $this->withToken($reviewerToken)->postJson($url, $decision)->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->withToken($reviewerToken)->postJson($url, $decision)->assertOk();
        $this->withToken($reviewerToken)->postJson($url, ['decision' => 'dismissed', 'resolution' => 'Different resolution.'])->assertConflict();
        $this->withToken($reviewerToken)->getJson($detail)->assertOk()->assertJsonPath('data.can_resolve', false);
        $this->assertSame('open', $due->fresh()->status);
        $this->assertSame(100.0, $due->fresh()->amount_paid);
        $this->assertDatabaseCount('property_payment_allocations', 1);
        $this->assertSame('resolved', $rights->status($claim, $debtor->id)['dispute']['status']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'finance.post_erasure_dispute_resolved')->count());
    }

    private function erasedDebtor(): array
    {
        Storage::fake('local');
        Storage::fake('public');
        $debtor = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $advertiser = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $property = Property::query()->create([
            'user_id' => $advertiser->id, 'title' => 'Synthetic listing', 'type' => 'apartment', 'purpose' => 'sale',
            'price' => 100000, 'currency' => 'YER', 'latitude' => 15.35, 'longitude' => 44.2,
        ]);
        $term = PropertyDealFinancialTerm::query()->create([
            'property_id' => $property->id, 'buyer_user_id' => $debtor->id, 'advertiser_user_id' => $advertiser->id,
            'transaction_type' => 'sale', 'advertiser_type' => 'broker', 'sai_payer' => 'buyer', 'currency' => 'YER',
            'base_amount' => 100000, 'sai_total_amount' => 1000, 'platform_share_amount' => 500, 'advertiser_sai_share_amount' => 900,
        ]);
        $due = PropertyPlatformReceivable::query()->create([
            'reference' => 'DUE-'.Str::upper(Str::random(10)), 'deal_financial_term_id' => $term->id, 'property_id' => $property->id,
            'advertiser_user_id' => $advertiser->id, 'debtor_user_id' => $debtor->id, 'debtor_role' => 'buyer', 'currency' => 'YER',
            'amount_total' => 500, 'amount_paid' => 0, 'status' => 'open', 'confirmed_direct_at' => now(), 'due_at' => now()->addDay(),
        ]);
        $receipt = app(AccountErasureService::class)->erase($debtor, Request::create('/api/account', 'DELETE'))['receipt_reference'];

        return [$debtor->fresh(), $due, $receipt];
    }

    private function method(): PropertyPaymentMethod
    {
        return PropertyPaymentMethod::query()->create([
            'key' => 'synthetic-'.Str::lower(Str::random(10)), 'name_ar' => 'Synthetic payment', 'currency' => 'YER',
            'beneficiary_name' => 'Synthetic beneficiary', 'destination_label' => 'Synthetic ref', 'destination_value' => 'synthetic-only',
            'is_enabled' => true,
        ]);
    }

    private function assertHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('The unauthorized operation should have been rejected.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
