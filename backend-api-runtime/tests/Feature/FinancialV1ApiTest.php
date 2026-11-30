<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\PropertyPayment;
use App\Models\PropertyPaymentMethod;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\FinancialSupportTaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use App\Services\PropertyFinancialService;
use App\Services\SupportTaskService;
use Tests\TestCase;

class FinancialV1ApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['broker_experience.legacy_contract_creation'=>true]);
    }

    public function test_financial_routes_require_authentication(): void
    {
        $this->getJson('/api/finance/payments/mine')->assertUnauthorized();
        $this->getJson('/api/finance/account')->assertUnauthorized();
        $this->getJson('/api/admin/finance/summary')->assertUnauthorized();
    }

    public function test_support_roles_receive_payment_review_without_finance_management(): void
    {
        $reviewId = DB::table('permissions')->where('key', 'payments.review')->value('id');
        $viewId = DB::table('permissions')->where('key', 'finance.view')->value('id');
        $manageId = DB::table('permissions')->where('key', 'finance.manage')->value('id');

        $roleId = DB::table('roles')->where('key', 'support_agent')->value('id');
        $this->assertDatabaseHas('role_permission', ['role_id' => $roleId, 'permission_id' => $reviewId]);
        $this->assertDatabaseMissing('role_permission', ['role_id' => $roleId, 'permission_id' => $viewId]);
        $this->assertDatabaseMissing('role_permission', ['role_id' => $roleId, 'permission_id' => $manageId]);
    }

    public function test_accepted_agreement_freezes_financial_terms_once(): void
    {
        [$agreementId, $property, $advertiser, $buyer, $advertiserHeaders, $buyerHeaders] = $this->acceptedSaleDeal('buyer');

        $this->assertDatabaseCount('property_deal_financial_terms', 1);
        $this->assertDatabaseHas('property_deal_financial_terms', [
            'property_agreement_id'=>$agreementId,
            'property_id'=>$property->id,
            'buyer_user_id'=>$buyer->id,
            'advertiser_user_id'=>$advertiser->id,
            'transaction_type'=>'sale',
            'sai_payer'=>'buyer',
            'base_amount'=>90_000_000,
            'sai_total_amount'=>900_000,
            'platform_share_amount'=>900_000,
        ]);

        $revisionId = (int) DB::table('property_agreement_revisions')->where('property_agreement_id', $agreementId)->value('id');
        $this->withHeaders($advertiserHeaders)->postJson("/api/agreements/$agreementId/accept", ['revision_id'=>$revisionId])->assertOk();
        $this->assertDatabaseCount('property_deal_financial_terms', 1);

        $this->withHeaders($buyerHeaders)->getJson("/api/finance/agreements/$agreementId")
            ->assertOk()
            ->assertJsonPath('data.base_amount', 90000000)
            ->assertJsonPath('data.sai_total_amount', 900000)
            ->assertJsonPath('data.required_full_payment', 90900000);
    }

    public function test_public_property_uses_financial_price_display_without_internal_split(): void
    {
        [$advertiser] = $this->user('financial-price-owner@example.test', '+967772000011');
        $property = $this->property($advertiser, 100_000_000, 'Financial public price');
        $term = $this->term($property, 'buyer');
        $property->forceFill(['current_sai_term_id'=>$term->id, 'price_display_mode'=>'includes_sai'])->save();

        $this->flushHeaders();
        $this->getJson("/api/properties/{$property->id}")
            ->assertOk()
            ->assertJsonPath('data.base_price', 100000000)
            ->assertJsonPath('data.display_price', 101000000)
            ->assertJsonPath('data.price_display_note', 'المبلغ شامل السعي')
            ->assertJsonPath('data.sai.amount', 1000000)
            ->assertJsonMissingPath('data.platform_share_amount')
            ->assertJsonMissingPath('data.advertiser_sai_share_amount');
    }

    public function test_direct_deal_creates_24_hour_receivable_and_keeps_listings_available_after_deadline(): void
    {
        [$agreementId, $property, $advertiser, , $advertiserHeaders, $buyerHeaders] = $this->acceptedSaleDeal('seller');

        $this->withHeaders($buyerHeaders)
            ->postJson("/api/finance/agreements/$agreementId/direct-confirmation", ['decision'=>'confirmed'])
            ->assertOk()->assertJsonPath('data.completed', false);

        $this->withHeaders($advertiserHeaders)
            ->postJson("/api/finance/agreements/$agreementId/direct-confirmation", ['decision'=>'confirmed'])
            ->assertOk()->assertJsonPath('data.completed', true);

        $receivable = DB::table('property_platform_receivables')->where('advertiser_user_id', $advertiser->id)->first();
        $this->assertNotNull($receivable);
        $this->assertSame('open', $receivable->status);
        $this->assertEquals(900000.0, (float) $receivable->amount_total);
        $this->assertTrue(now()->diffInMinutes(\Carbon\Carbon::parse($receivable->due_at), false) >= 1439);
        $this->assertDatabaseMissing('property_financial_holds', [
            'user_id'=>$advertiser->id,
            'reason'=>'platform_receivable_open',
            'source_id'=>$receivable->id,
        ]);
        $this->assertDatabaseHas('property_financial_ledger_entries', [
            'entry_type'=>'platform_receivable_created',
            'source_type'=>'property_platform_receivable',
            'source_id'=>$receivable->id,
        ]);

        $this->withHeaders($advertiserHeaders)
            ->postJson('/api/properties', [])
            ->assertUnprocessable();

        $this->flushHeaders();
        $this->getJson("/api/properties/{$property->id}")->assertOk();

        DB::table('property_platform_receivables')->where('id', $receivable->id)->update([
            'due_at'=>now()->subMinute(),
            'updated_at'=>now(),
        ]);
        $this->getJson("/api/properties/{$property->id}")->assertOk();
        $this->getJson('/api/properties')
            ->assertOk()
            ->assertJsonFragment(['id'=>$property->id]);

        $this->withHeaders($advertiserHeaders)
            ->getJson('/api/properties/mine/list')
            ->assertOk()
            ->assertJsonFragment(['id'=>$property->id]);
        $this->assertDatabaseHas('properties', ['id'=>$property->id, 'status'=>'published']);
    }

    public function test_rental_financial_configuration_is_complete_and_snapshotted_on_listing(): void
    {
        [$advertiser, $headers] = $this->user('financial-rent-owner@example.test', '+967772000041');
        $property = $this->property($advertiser, 1_000_000, 'Financial rent config');
        $property->forceFill(['purpose'=>'rent','status'=>'draft','review_status'=>'draft','published_at'=>null])->saveQuietly();

        $this->withHeaders($headers)->patchJson("/api/properties/{$property->id}/financial-config", [
            'monthly_rent'=>250000,
            'rental_term_months'=>12,
            'advance_months'=>3,
            'price_display_mode'=>'excludes_sai',
        ])->assertOk()
          ->assertJsonPath('data.price', 750000)
          ->assertJsonPath('data.monthly_rent', 250000)
          ->assertJsonPath('data.rental_term_months', 12)
          ->assertJsonPath('data.advance_months', 3);

        $this->assertDatabaseHas('properties', [
            'id'=>$property->id,'purpose'=>'rent','price'=>750000,
            'monthly_rent'=>250000,'rental_term_months'=>12,'advance_months'=>3,
            'price_display_mode'=>'excludes_sai',
        ]);
        $this->withHeaders($headers)->patchJson("/api/properties/{$property->id}/financial-config", [
            'monthly_rent'=>250000,'rental_term_months'=>2,'advance_months'=>3,
        ])->assertStatus(422);
    }

    public function test_advertiser_can_submit_a_private_receipt_without_sender_details_and_reopen_the_receivable(): void
    {
        config(['services.supabase_storage.enabled' => false]);
        Storage::fake('local');
        Storage::fake('public');

        [$agreementId, , , , $advertiserHeaders, $buyerHeaders] = $this->acceptedSaleDeal('seller');
        $confirmation = "/api/finance/agreements/$agreementId/direct-confirmation";
        $this->withHeaders($buyerHeaders)->postJson($confirmation, ['decision' => 'confirmed'])->assertOk();
        $dueId = $this->withHeaders($advertiserHeaders)
            ->postJson($confirmation, ['decision' => 'confirmed'])
            ->assertOk()->json('data.receivable.id');
        $receivablePath = "/api/finance/receivables/$dueId";

        $wallet = PropertyPaymentMethod::query()->where('key', 'jeeb')->firstOrFail();
        $this->assertTrue($wallet->requires_sender_phone);
        PropertyPaymentMethod::query()->where('key', 'kuraimi')->update(['allows_sai_only' => false]);

        $detail = $this->getJson($receivablePath)
            ->assertOk()
            ->assertJsonPath('data.receivable.id', $dueId)
            ->assertJsonPath('data.receivable.remaining_amount', 900_000)
            ->assertJsonPath('data.can_pay_full', false)
            ->assertJsonCount(0, 'data.payments');
        $methods = collect($detail->json('data.payment_methods'))->keyBy('key');
        $this->assertTrue($methods['jeeb']['available']);
        $this->assertFalse($methods['kuraimi']['available']);
        $this->withHeaders($buyerHeaders)->getJson($receivablePath)->assertForbidden();

        $legacyPaymentId = $this->withHeaders($advertiserHeaders)
            ->postJson("/api/finance/agreements/$agreementId/payments", [
                'mode' => 'platform_sai_only',
                'payment_method_id' => $wallet->id,
            ])->assertCreated()->json('data.id');
        $paymentId = $this->postJson($receivablePath.'/payments', ['payment_method_id' => $wallet->id])
            ->assertCreated()
            ->assertJsonPath('data.required_amount', 900_000)
            ->json('data.id');
        $this->assertNotSame($legacyPaymentId, $paymentId);
        $receipt = fn (): UploadedFile => UploadedFile::fake()->createWithContent(
            'receipt.png',
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1EAAAAASUVORK5CYII='),
        );
        $proofPath = "/api/finance/payments/$paymentId/proof";
        $this->post("/api/finance/payments/$legacyPaymentId/proof", ['proof' => $receipt()])
            ->assertUnprocessable()->assertJsonValidationErrors('sender_phone');
        $this->post($proofPath, [])
            ->assertUnprocessable()->assertJsonValidationErrors('proof');
        $this->post($proofPath, ['proof' => $receipt()])
            ->assertOk()
            ->assertJsonPath('data.status', 'proof_submitted')
            ->assertJsonPath('data.sender_name', null)
            ->assertJsonPath('data.sender_phone', null)
            ->assertJsonPath('data.provider_reference', null)
            ->assertJsonPath('data.has_proof', true);

        $payment = PropertyPayment::query()->findOrFail($paymentId);
        Storage::disk('local')->assertExists($payment->proof_path);
        Storage::disk('public')->assertMissing($payment->proof_path);
        $this->getJson($receivablePath)
            ->assertOk()
            ->assertJsonPath('data.receivable.amount_paid', 0)
            ->assertJsonPath('data.receivable.remaining_amount', 900_000)
            ->assertJsonCount(1, 'data.payments')
            ->assertJsonPath('data.payments.0.id', $paymentId)
            ->assertJsonPath('data.payments.0.status', 'proof_submitted');
        $this->get($proofPath)->assertOk();
        $this->withHeaders($buyerHeaders)->get($proofPath)->assertForbidden();
    }

    public function test_published_sai_attestation_uses_exact_snapshot_and_disappears_from_pending(): void
    {
        [$advertiser, $headers] = $this->user('financial-oath-owner@example.test', '+967772000042');
        $property = $this->property($advertiser, 100_000_000, 'Financial oath');
        $term = $this->term($property, 'seller');
        $property->forceFill(['current_sai_term_id'=>$term->id])->saveQuietly();

        $this->withHeaders($headers)->getJson('/api/finance/sai-attestations/pending')
            ->assertOk()->assertJsonFragment(['property_id'=>$property->id,'text'=>PropertyFinancialService::SAI_ATTESTATION_TEXT]);
        $this->withHeaders($headers)->postJson("/api/properties/{$property->id}/sai-attestation", ['accepted'=>false])->assertStatus(422);
        $this->withHeaders($headers)->postJson("/api/properties/{$property->id}/sai-attestation", ['accepted'=>true])->assertOk();
        $this->assertDatabaseHas('property_sai_attestations', [
            'property_id'=>$property->id,'sai_term_id'=>$term->id,'user_id'=>$advertiser->id,
            'text_snapshot'=>PropertyFinancialService::SAI_ATTESTATION_TEXT,
        ]);
        $this->withHeaders($headers)->getJson('/api/finance/sai-attestations/pending')->assertOk()->assertJsonMissing(['property_id'=>$property->id]);
    }

    public function test_payment_review_task_is_visible_claimed_and_reviewed_only_by_assigned_agent(): void
    {
        [$agreementId, $property, , $buyer, , ] = $this->acceptedSaleDeal('buyer');
        $termId=(int)DB::table('property_deal_financial_terms')->where('property_agreement_id',$agreementId)->value('id');
        $methodId=(int)DB::table('property_payment_methods')->value('id');
        $paymentId=(int)DB::table('property_payments')->insertGetId([
            'reference'=>'PAY-TEST-REVIEW','deal_financial_term_id'=>$termId,'property_id'=>$property->id,
            'payer_user_id'=>$buyer->id,'advertiser_user_id'=>$property->user_id,'payment_method_id'=>$methodId,
            'mode'=>'platform_sai_only','status'=>'proof_submitted','required_amount'=>900000,'currency'=>'YER',
            'submitted_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
        ]);
        app(SupportTaskService::class)->projectPayment($paymentId);

        $projected=SupportTask::query()->where('source_type','payment_review')->where('source_id',$paymentId)->firstOrFail();
        $this->assertSame('new',$projected->status);
        $this->assertNull($projected->assigned_to_user_id);
        $this->assertNotNull($projected->support_team_id);

        [$agent, $agentHeaders] = $this->user(
            'financial-support-agent@example.test',
            '+967772000043',
            ['support_agent'],
        );
        $agent=$agent->fresh();
        $this->assertTrue($agent->hasRole('support_agent'));
        $this->assertTrue($agent->hasPermission('payments.review'));
        $this->assertFalse($agent->hasPermission('support.manage'));

        $this->withHeaders($agentHeaders)->getJson("/api/admin/finance/payments/$paymentId")->assertForbidden();
        $inbox=$this->withHeaders($agentHeaders)->getJson('/api/admin/workspace/tasks?scope=inbox&type=payment_review')->assertOk();

        $this->assertDatabaseHas('support_team_members',[
            'user_id'=>$agent->id,
            'support_team_id'=>$projected->support_team_id,
            'member_role'=>'agent',
        ]);
        $this->assertSame(1,(int)$inbox->json('meta.total'));
        $taskId=(int)$inbox->json('data.0.id');
        $this->assertSame((int)$projected->id,$taskId);

        [, $managerHeaders] = $this->user('financial-platform-admin@example.test', '+967772000044', ['platform_admin']);
        $this->withHeaders($managerHeaders)->putJson("/api/admin/workspace/tasks/$taskId/assign", ['user_id' => $agent->id])
            ->assertOk()->assertJsonPath('data.assignment_source', 'assigned')->assertJsonPath('data.claimed_at', null);
        $this->withHeaders($agentHeaders)->getJson("/api/admin/finance/payments/$paymentId")->assertForbidden();
        $this->withHeaders($agentHeaders)->postJson("/api/admin/finance/payments/$paymentId/review", ['decision' => 'confirm'])
            ->assertForbidden();

        $this->withHeaders($agentHeaders)->postJson("/api/admin/workspace/tasks/$taskId/claim")->assertOk()->assertJsonPath('data.is_mine',true);
        $this->withHeaders($agentHeaders)->getJson("/api/admin/finance/payments/$paymentId")->assertOk()->assertJsonPath('data.status','under_review');
        $this->withHeaders($agentHeaders)->postJson("/api/admin/finance/payments/$paymentId/review",['decision'=>'correction','note'=>'صورة الإثبات غير واضحة'])->assertOk()->assertJsonPath('data.status','correction_required');
        $this->assertDatabaseHas('support_tasks',['id'=>$taskId,'source_type'=>'payment_review','status'=>'waiting_user','assigned_to_user_id'=>$agent->id]);

        $payment = PropertyPayment::query()->findOrFail($paymentId);
        $payment->forceFill(['status' => 'proof_submitted'])->save();
        $this->assertSame($taskId, app(FinancialSupportTaskService::class)->projectPayment($payment)->id);
        $this->assertDatabaseHas('support_tasks', ['id' => $taskId, 'status' => 'needs_followup', 'assigned_to_user_id' => $agent->id]);
    }

    public function test_receivable_follow_up_is_scoped_idempotent_and_settles_with_the_ledger(): void
    {
        [$agreementId, $property, $advertiser, , $advertiserHeaders, $buyerHeaders] = $this->acceptedSaleDeal('seller');
        $confirm = "/api/finance/agreements/$agreementId/direct-confirmation";
        $this->withHeaders($buyerHeaders)->postJson($confirm, ['decision' => 'confirmed'])->assertOk();
        $dueId = $this->withHeaders($advertiserHeaders)->postJson($confirm, ['decision' => 'confirmed'])
            ->assertOk()->json('data.receivable.id');
        $path = "/api/admin/finance/receivables/$dueId/follow-up";
        $this->getJson($path)->assertForbidden();

        [, $executiveHeaders] = $this->user('receivable-executive@example.test', '+967772000051', ['super_admin']);
        [$assignee, $agentHeaders] = $this->user('receivable-agent@example.test', '+967772000052', ['support_agent']);
        [$other, $otherHeaders] = $this->user('receivable-other@example.test', '+967772000053', ['support_agent']);
        $fallback = DB::table('support_teams')->where('is_fallback', true)->value('id');
        foreach ([$assignee, $other] as $employee) {
            DB::table('support_team_members')->insert([
                'support_team_id' => $fallback,
                'user_id' => $employee->id,
                'member_role' => 'agent',
                'is_available' => true,
                'capacity' => 10,
                'joined_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // An existing partial payment must leave only the currently outstanding amount.
        DB::table('property_platform_receivables')->where('id', $dueId)->update(['amount_paid' => 200_000]);
        $reminders = app(\App\Services\DeadlineReminderService::class);
        $followUp = app(\App\Services\ReceivableFollowUpService::class);
        $reminders->receivables();
        $this->assertSame(0, $followUp->overview()['unassigned_receivables_count']);
        $this->withHeaders($executiveHeaders)->getJson($path)->assertOk()->assertJsonPath('data.can_assign', false);

        $this->travel(24)->hours();
        $reminders->receivables();
        $reminders->receivables();
        $this->assertSame(1, $followUp->overview()['unassigned_receivables_count']);
        $this->assertSame($dueId, $followUp->overview()['unassigned_receivables']->first()['id']);
        $this->assertSame(1, DB::table('user_notifications')->where('entity_id', $dueId)->where('type', 'platform_receivable_reminder')->count());
        $this->travelBack();

        $this->withHeaders($executiveHeaders)->getJson($path)->assertOk()
            ->assertJsonPath('data.remaining_amount', 700_000)
            ->assertJsonPath('data.can_assign', true)
            ->assertJsonPath('data.can_message', false);
        $this->withHeaders($agentHeaders)->postJson($path.'/assign', ['employee_id' => $assignee->id])->assertForbidden();
        $this->withHeaders($executiveHeaders)->postJson($path.'/assign', ['employee_id' => $advertiser->id])->assertUnprocessable();
        $taskId = $this->postJson($path.'/assign', ['employee_id' => $assignee->id])->assertOk()
            ->assertJsonPath('data.can_assign', false)->assertJsonPath('data.can_message', true)->json('data.task_id');
        $this->assertSame(0, $followUp->overview()['unassigned_receivables_count']);
        $this->assertDatabaseHas('support_cases', [
            'review_task_id' => $taskId, 'target_id' => $dueId, 'target_type' => 'receivable_followup',
            'requester_user_id' => $advertiser->id, 'assigned_to_user_id' => $assignee->id,
        ]);
        $case = \App\Models\SupportCase::query()->where('review_task_id', $taskId)->firstOrFail();
        $this->postJson($path.'/assign', ['employee_id' => $assignee->id])->assertOk()->assertJsonPath('data.task_id', $taskId);
        $this->postJson($path.'/assign', ['employee_id' => $other->id])->assertConflict();
        $this->assertSame(1, DB::table('support_tasks')->where('source_type', 'receivable_followup')->where('source_id', $dueId)->count());
        $this->assertSame(1, DB::table('support_task_events')->where('support_task_id', $taskId)->where('event', 'assigned')->count());
        $this->withHeaders($otherHeaders)->getJson($path)->assertForbidden();
        $this->withHeaders($agentHeaders)->getJson($path)->assertOk()->assertJsonPath('data.task_id', $taskId);
        $this->withHeaders($advertiserHeaders)->getJson("/api/support/cases/{$case->id}")->assertOk()
            ->assertJsonPath('data.target_preview.id', $dueId)->assertJsonPath('data.assigned_to_user_id', $assignee->id);
        $this->assertDatabaseHas('support_case_events', ['support_case_id' => $case->id, 'event' => 'requester_opened']);
        $this->withHeaders($agentHeaders)->postJson("/api/admin/workspace/tasks/$taskId/claim")->assertOk();
        $reminderRequest = ['body' => 'يرجى إرفاق إيصال السداد.', 'client_key' => 'receivable-reminder-test'];
        $reminderPath = "/api/admin/workspace/receivables/$dueId/reminder";
        $this->postJson($reminderPath, $reminderRequest)->assertOk()->assertJsonPath('data.support_case_id', $case->id);
        $this->postJson($reminderPath, $reminderRequest)->assertOk();
        $this->assertSame(2, DB::table('user_notifications')->where('entity_id', $dueId)->where('type', 'platform_receivable_reminder')->count());

        $restrictionId = $this->withHeaders($executiveHeaders)
            ->postJson("/api/admin/workspace/general-manager/accounts/{$advertiser->id}/restrictions", [
                'kind' => 'debt_payment_only', 'reason' => 'لم يُعتمد سداد المستحق.',
                'receivable_id' => $dueId, 'duration_days' => 7,
            ])->assertCreated()->json('data.id');
        $this->withHeaders($advertiserHeaders)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.user.payment_only_receivable_id', $dueId);
        $this->getJson("/api/finance/receivables/$dueId")->assertOk();
        $this->getJson('/api/finance/account')->assertOk()->assertJsonCount(1, 'data.receivables')
            ->assertJsonPath('data.receivables.0.id', $dueId)->assertJsonCount(0, 'data.deals');
        $this->getJson('/api/properties/mine/list')->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');

        $termId = DB::table('property_platform_receivables')->where('id', $dueId)->value('deal_financial_term_id');
        $payment = PropertyPayment::query()->create([
            'reference' => 'PAY-FOLLOW-UP-BALANCE',
            'deal_financial_term_id' => $termId,
            'property_id' => $property->id,
            'payment_method_id' => DB::table('property_payment_methods')->value('id'),
            'payer_user_id' => $advertiser->id,
            'advertiser_user_id' => $advertiser->id,
            'mode' => 'platform_receivable',
            'status' => 'proof_submitted',
            'required_amount' => 700_000,
            'currency' => 'YER',
            'submitted_at' => now(),
        ]);
        $receiptTask = app(FinancialSupportTaskService::class)->projectPayment($payment);
        $this->assertNotEquals($taskId, $receiptTask->id);
        $this->withHeaders($agentHeaders)->getJson($path)->assertOk()->assertJsonPath('data.awaiting_review', true);
        $this->withHeaders($executiveHeaders)->postJson("/api/admin/finance/payments/{$payment->id}/review", [
            'decision' => 'confirm',
        ])->assertOk();
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.remaining_amount', 0)
            ->assertJsonPath('data.can_message', false)
            ->assertJsonPath('data.awaiting_review', false);
        $this->assertDatabaseHas('support_tasks', [
            'id' => $taskId,
            'source_type' => 'receivable_followup',
            'status' => 'completed',
            'assigned_to_user_id' => $assignee->id,
        ]);
        $this->assertDatabaseHas('support_cases', ['id' => $case->id, 'status' => 'resolved']);
        $this->withHeaders($executiveHeaders)
            ->getJson('/api/admin/workspace/general-manager/restrictions?user_id='.$advertiser->id)
            ->assertOk()->assertJsonPath('data.0.id', $restrictionId)
            ->assertJsonPath('data.0.receivable_status', 'paid')
            ->assertJsonPath('data.0.automatically_lifted', true)->assertJsonPath('data.0.active', false);
        $this->withHeaders($advertiserHeaders)->getJson('/api/properties/mine/list')->assertOk();
    }

    public function test_publication_only_restriction_preserves_current_listing_and_records_manual_lift(): void
    {
        [$advertiser, $advertiserHeaders] = $this->user('publication-limited@example.test', '+967772000054');
        [, $executiveHeaders] = $this->user('publication-manager@example.test', '+967772000055', ['super_admin']);
        $property = $this->property($advertiser, 1_000_000, 'Existing public listing');
        $base = '/api/admin/workspace/general-manager';
        $id = $this->withHeaders($executiveHeaders)->postJson("$base/accounts/{$advertiser->id}/restrictions", [
            'kind' => 'publication', 'reason' => 'مراجعة نشر الإعلانات الجديدة',
        ])->assertCreated()->assertJsonPath('data.active', true)->json('data.id');
        $this->flushHeaders();
        $this->getJson("/api/properties/{$property->id}")->assertOk();
        $this->withHeaders($advertiserHeaders)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.user.can_create_listing', false)->assertJsonPath('data.user.can_manage_existing_listings', true);
        $this->getJson("/api/support/moderation/$id")->assertOk()
            ->assertJsonPath('data.reason', 'مراجعة نشر الإعلانات الجديدة');
        $this->postJson('/api/properties')->assertForbidden();
        $this->withHeaders($executiveHeaders)->postJson("$base/restrictions/$id/lift", ['reason' => 'اكتملت المراجعة'])
            ->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.lift_reason', 'اكتملت المراجعة');
        $this->withHeaders($advertiserHeaders)->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.user.can_create_listing', true);
        $this->getJson("/api/support/moderation/$id")->assertOk()->assertJsonPath('data.reason', 'اكتملت المراجعة');
    }

    public function test_payment_review_uses_the_shared_inbox_and_records_the_property_governorate(): void
    {
        [$agreementId, $property, , $buyer] = $this->acceptedSaleDeal('buyer');
        $property->forceFill(['address' => 'المحافظة: محافظة ذمار - المدينة: ذمار', 'latitude'=>14.55, 'longitude'=>44.4, 'geo_cell_id' => null])->saveQuietly();
        $provinceId = (int) DB::table('governorates')->where('code', 'DHAMAR')->value('id');
        $localTeamId = (int) DB::table('support_teams')->where('governorate_id', $provinceId)->value('id');
        $fallbackTeamId = (int) DB::table('support_teams')->where('is_fallback', true)->value('id');
        $payment = PropertyPayment::query()->create([
            'reference' => 'PAY-REGIONAL-REVIEW',
            'deal_financial_term_id' => DB::table('property_deal_financial_terms')->where('property_agreement_id', $agreementId)->value('id'),
            'property_id' => $property->id,
            'payer_user_id' => $buyer->id,
            'advertiser_user_id' => $property->user_id,
            'payment_method_id' => DB::table('property_payment_methods')->value('id'),
            'mode' => 'platform_sai_only', 'status' => 'proof_submitted', 'required_amount' => 900_000, 'currency' => 'YER',
            'submitted_at' => now(),
        ]);

        $service = app(FinancialSupportTaskService::class);
        $task = $service->projectPayment($payment);
        $this->assertSame($fallbackTeamId, (int) $task->support_team_id);
        $this->assertSame($provinceId, (int) $task->governorate_id);

        [$reviewer] = $this->user(
            'financial-regional-reviewer@example.test', '+967772000045', ['support_agent'],
        );
        DB::table('support_team_members')->insert([
            'support_team_id' => $localTeamId, 'user_id' => $reviewer->id,
            'member_role' => 'agent', 'is_available' => true, 'capacity' => 10,
            'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $task = $service->projectPayment($payment);
        $this->assertSame($fallbackTeamId, (int) $task->support_team_id);
        $this->assertSame($provinceId, (int) $task->governorate_id);
        $task->forceFill(['support_team_id' => $fallbackTeamId, 'governorate_id' => null])->save();
        $service->refreshUnassignedRouting();
        $this->assertDatabaseHas('support_tasks', [
            'id' => $task->id, 'support_team_id' => $fallbackTeamId, 'governorate_id' => $provinceId,
        ]);
    }

    public function test_batched_overdue_checks_preserve_visibility_and_financial_amounts(): void
    {
        [$agreementId,$property,$advertiser,$buyer,$advertiserHeaders,$buyerHeaders]=$this->acceptedSaleDeal('seller');
        $this->withHeaders($buyerHeaders)->postJson("/api/finance/agreements/$agreementId/direct-confirmation",['decision'=>'confirmed'])->assertOk();
        $this->withHeaders($advertiserHeaders)->postJson("/api/finance/agreements/$agreementId/direct-confirmation",['decision'=>'confirmed'])->assertOk();
        $receivable=DB::table('property_platform_receivables')->where('advertiser_user_id',$advertiser->id)->first();
        $this->assertNotNull($receivable);
        DB::table('property_platform_receivables')->where('id',$receivable->id)->update(['due_at'=>now()->subMinute()]);
        $ledgerCount=DB::table('property_financial_ledger_entries')->count();
        $service=app(PropertyFinancialService::class);
        $result=$service->overdueReceivablesFor([$advertiser->id,$buyer->id,$advertiser->id]);
        $this->assertTrue($result[$advertiser->id]);$this->assertFalse($result[$buyer->id]);
        $this->assertDatabaseHas('property_platform_receivables',['id'=>$receivable->id,'status'=>'open',
            'amount_total'=>$receivable->amount_total,'amount_paid'=>$receivable->amount_paid,'currency'=>$receivable->currency]);
        $this->assertNull($property->fresh()->financial_hold_at);
        $this->assertSame($ledgerCount,DB::table('property_financial_ledger_entries')->count());
        $count=DB::table('user_notifications')->where('user_id',$advertiser->id)->where('type','financial_hold_started')->count();
        $this->assertSame(0,$count);
        $service->overdueReceivablesFor([$advertiser->id,$buyer->id]);
        $this->assertSame($count,DB::table('user_notifications')->where('user_id',$advertiser->id)->where('type','financial_hold_started')->count());
        // Preserve disputed status and the exact paid/due predicates too.
        DB::table('property_platform_receivables')->where('id',$receivable->id)->update(['status'=>'disputed']);
        $this->assertTrue($service->overdueReceivablesFor([$advertiser->id])[$advertiser->id]);
        $this->assertDatabaseHas('property_platform_receivables',['id'=>$receivable->id,'status'=>'disputed']);
        DB::table('property_platform_receivables')->where('id',$receivable->id)->update(['amount_paid'=>$receivable->amount_total]);
        $this->assertFalse($service->overdueReceivablesFor([$advertiser->id])[$advertiser->id]);
        $this->assertSame([],$service->overdueReceivablesFor([]));
    }

    public function test_advertiser_and_manager_totals_keep_sale_currencies_separate(): void
    {
        [$yerId, , $advertiser, , $headers] = $this->acceptedSaleDeal('seller');
        [$usdId] = $this->acceptedSaleDeal('buyer', 'USD', [$advertiser, $headers]);
        foreach ([[$yerId, 'YER', 20000], [$usdId, 'USD', 12.50]] as [$id, $currency, $amount]) {
            $term = DB::table('property_deal_financial_terms')->where('property_agreement_id', $id)->first();
            $this->assertSame($currency, $term->currency);
            DB::table('property_payouts')->insert([
                'reference' => 'PAYOUT-'.$id, 'deal_financial_term_id' => $term->id,
                'advertiser_user_id' => $advertiser->id, 'amount' => $amount, 'currency' => $currency,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->withHeaders($headers)->getJson('/api/finance/account')->assertOk()
            ->assertJsonPath('data.summary.amounts_by_currency.pending_payouts.YER', 20000)
            ->assertJsonPath('data.summary.amounts_by_currency.pending_payouts.USD', 12.5)
            ->assertJsonPath('data.summary.pending_payouts', 20000);
        [, $managerHeaders] = $this->user('finance-manager@example.test', '+967770008856', ['super_admin']);
        $this->withHeaders($managerHeaders)->getJson('/api/admin/finance/summary')->assertOk()
            ->assertJsonPath('data.amounts_by_currency.pending_payouts_amount.USD', 12.5)
            ->assertJsonPath('data.pending_payouts_amount', 20000)
            ->assertJsonPath('data.amounts_by_currency.gross_transaction_value.USD', 90000000)
            ->assertJsonPath('data.gross_transaction_value', 90000000);
    }

    public function test_finance_reports_both_parts_of_sanaa_once_using_the_property_location(): void
    {
        $sanaa = (int) DB::table('governorates')->where('code', 'SANAA')->value('id');
        $team = DB::table('support_teams')->where('code', 'general-support')->value('id');
        [$agent] = $this->user('finance-sanaa-agent@example.test', '+967772001101', ['support_agent']);
        [, $executiveHeaders] = $this->user('finance-sanaa-executive@example.test', '+967772001102', ['super_admin']);
        DB::table('support_team_members')->insert([
            'support_team_id' => $team, 'user_id' => $agent->id, 'member_role' => 'agent',
            'is_available' => true, 'capacity' => 10, 'joined_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // Former Amanat city, surrounding Sana'a governorate, and neighboring Dhamar.
        $properties = [
            'city' => [15.3694, 44.191, 'YER', 200_000, '1103', '1104'],
            'province' => [15.501, 44.1, 'USD', 100_000, '1105', '1106'],
            'outside' => [14.55, 44.4, 'YER', 300_000, '1107', '1108'],
        ];
        $dues = [];
        foreach ($properties as $area => [$latitude, $longitude, $currency, $paid, $sellerPhone, $buyerPhone]) {
            $seller = $this->user("finance-sanaa-$area-seller@example.test", '+96777200'.$sellerPhone);
            $buyer = $this->user("finance-sanaa-$area-buyer@example.test", '+96777200'.$buyerPhone);
            [$agreement, $property, $advertiser, , $advertiserHeaders, $buyerHeaders] = $this->acceptedSaleDeal('seller', $currency, $seller, $buyer);
            $property->forceFill(['latitude' => $latitude, 'longitude' => $longitude, 'geo_cell_id' => null])->saveQuietly();

            $confirm = "/api/finance/agreements/$agreement/direct-confirmation";
            $this->withHeaders($buyerHeaders)->postJson($confirm, ['decision' => 'confirmed'])->assertOk();
            $dueId = $this->withHeaders($advertiserHeaders)->postJson($confirm, ['decision' => 'confirmed'])
                ->assertOk()->json('data.receivable.id');
            $dues[$area] = $dueId;
            DB::table('property_platform_receivables')->where('id', $dueId)->update(['amount_paid' => $paid]);
            $term = DB::table('property_platform_receivables')->where('id', $dueId)->value('deal_financial_term_id');
            $payment = [
                'deal_financial_term_id' => $term, 'property_id' => $property->id,
                'payer_user_id' => $advertiser->id, 'advertiser_user_id' => $advertiser->id,
                'mode' => 'platform_receivable', 'required_amount' => $paid, 'currency' => $currency,
            ];
            PropertyPayment::query()->create($payment + [
                'reference' => 'PAY-SANAA-'.$area, 'status' => 'confirmed', 'confirmed_at' => now(),
            ]);
            if ($area === 'city') {
                PropertyPayment::query()->create($payment + [
                    'reference' => 'PAY-SANAA-PENDING', 'status' => 'proof_submitted', 'submitted_at' => now(),
                ]);
            }
        }

        $workspace = '/api/admin/finance/workspace?period=all';
        $this->withHeaders($executiveHeaders)->getJson($workspace.'&governorate_id='.$sanaa)->assertOk()
            ->assertJsonCount(2, 'data.deals')
            ->assertJsonPath('data.deals.0.governorate_name', 'صنعاء')
            ->assertJsonPath('data.deals.1.governorate_name', 'صنعاء')
            ->assertJsonCount(3, 'data.payments')
            ->assertJsonCount(2, 'data.collection.receivables')
            ->assertJsonPath('data.collection.receivables.0.id', $dues['city'])
            ->assertJsonPath('data.collection.receivables.1.id', $dues['province'])
            ->assertJsonPath('data.collection.outstanding_amounts.YER', 700_000)
            ->assertJsonPath('data.collection.outstanding_amounts.USD', 800_000)
            ->assertJsonPath('data.collection.confirmed_amounts.YER', 200_000)
            ->assertJsonPath('data.collection.confirmed_amounts.USD', 100_000)
            ->assertJsonPath('data.summary.amounts_by_currency.open_receivables_amount.YER', 700_000);
        $this->getJson($workspace)->assertOk()
            ->assertJsonCount(3, 'data.deals')
            ->assertJsonCount(4, 'data.payments')
            ->assertJsonCount(3, 'data.collection.receivables')
            ->assertJsonPath('data.collection.outstanding_amounts.YER', 1_300_000)
            ->assertJsonPath('data.collection.outstanding_amounts.USD', 800_000)
            ->assertJsonPath('data.collection.confirmed_amounts.YER', 500_000)
            ->assertJsonPath('data.collection.confirmed_amounts.USD', 100_000);

        DB::table('property_platform_receivables')->whereIn('id', $dues)->update(['due_at' => now()->subMinute()]);
        app(\App\Services\DeadlineReminderService::class)->receivables();
        $this->getJson('/api/admin/workspace/general-manager/operations?period=day&governorate_id='.$sanaa)->assertOk()
            ->assertJsonPath('data.finance_follow_up.outstanding_amounts.YER', 700_000)
            ->assertJsonPath('data.finance_follow_up.unassigned_receivable_id', $dues['province'])
            ->assertJsonPath('data.finance_follow_up.unassigned_receivables_count', 1);
        $taskId = $this->postJson('/api/admin/finance/receivables/'.$dues['province'].'/follow-up/assign', ['employee_id' => $agent->id])
            ->assertOk()->json('data.task_id');
        $this->assertDatabaseHas('support_tasks', [
            'id' => $taskId, 'source_id' => $dues['province'], 'source_type' => 'receivable_followup',
            'support_team_id' => $team, 'governorate_id' => $sanaa, 'assigned_to_user_id' => $agent->id,
        ]);
    }

    private function acceptedSaleDeal(string $payer, string $currency = 'YER', ?array $advertiserAccount = null, ?array $buyerAccount = null): array
    {
        [$advertiser, $advertiserHeaders] = $advertiserAccount ?? $this->user('financial-deal-owner-'.$payer.'@example.test', '+96777200'.($payer === 'buyer' ? '0021' : '0031'));
        [$buyer, $buyerHeaders] = $buyerAccount ?? $this->user('financial-deal-buyer-'.$payer.'@example.test', '+96777200'.($payer === 'buyer' ? '0022' : '0032'));
        $property = $this->property($advertiser, 100_000_000, 'Financial deal '.$payer);
        $term = $this->term($property, $payer);
        $property->forceFill(['currency'=>$currency, 'current_sai_term_id'=>$term->id, 'price_display_mode'=>$payer === 'buyer' ? 'excludes_sai' : null])->save();

        $threadId = (int) $this->withHeaders($buyerHeaders)
            ->postJson("/api/properties/{$property->id}/conversation")
            ->assertCreated()->json('data.id');

        $created = $this->withHeaders($buyerHeaders)
            ->postJson("/api/messages/threads/$threadId/agreement", [
                'agreed_amount'=>90_000_000,
                'currency'=>$currency,
            ])->assertCreated();
        $agreementId = (int) $created->json('data.id');
        $revisionId = (int) $created->json('data.current_revision.id');

        $this->withHeaders($buyerHeaders)
            ->postJson("/api/agreements/$agreementId/accept", ['revision_id'=>$revisionId])
            ->assertOk()->assertJsonPath('data.status', 'draft');
        $this->withHeaders($advertiserHeaders)
            ->postJson("/api/agreements/$agreementId/accept", ['revision_id'=>$revisionId])
            ->assertOk()->assertJsonPath('data.status', 'accepted');

        return [$agreementId, $property, $advertiser, $buyer, $advertiserHeaders, $buyerHeaders];
    }

    private function user(string $email, string $phone, array $roles = []): array
    {
        $user = User::query()->create([
            'name'=>'Financial V1 User',
            'email'=>$email,
            'phone'=>$phone,
            'phone_verified_at'=>now(),
            'profile_completed_at'=>now(),
            'account_status'=>User::STATUS_ACTIVE,
            'password'=>Hash::make('financial-v1-test-password'),
        ]);
        $roleIds = [];
        foreach (array_unique(array_merge(['registered_user'], $roles)) as $key) {
            $role = Role::query()->where('key', $key)->firstOrFail();
            $roleIds[$role->id] = ['assigned_by_user_id'=>null,'created_at'=>now()];
        }
        $user->roles()->sync($roleIds);
        $plain = 'finv1_'.substr(hash('sha512', $email), 0, 72);
        $user->apiTokens()->create([
            'name'=>'financial-v1-test',
            'token_hash'=>hash('sha256', $plain),
            'token_prefix'=>substr($plain, 0, 12),
            'expires_at'=>now()->addHour(),
        ]);
        return [$user, ['Authorization'=>'Bearer '.$plain, 'Accept'=>'application/json']];
    }

    private function property(User $advertiser, float $price, string $title): Property
    {
        $asset = PropertyAsset::query()->create([
            'created_by_user_id'=>$advertiser->id,
            'identity_hash'=>hash('sha256', $title.uniqid('', true)),
            'identity_version'=>1,
            'property_type'=>'apartment',
            'canonical_address'=>'Financial V1 address',
            'canonical_latitude'=>15.3694,
            'canonical_longitude'=>44.1910,
            'area_m2'=>120,
            'bedrooms'=>3,
            'bathrooms'=>2,
            'status'=>'active',
        ]);
        return Property::query()->create([
            'user_id'=>$advertiser->id,
            'property_asset_id'=>$asset->id,
            'title'=>$title,
            'description'=>'Financial V1 acceptance fixture',
            'purpose'=>'sale',
            'type'=>'apartment',
            'price'=>$price,
            'currency'=>'YER',
            'area_m2'=>120,
            'bedrooms'=>3,
            'bathrooms'=>2,
            'address'=>'Financial V1 address',
            'latitude'=>15.3694,
            'longitude'=>44.1910,
            'status'=>'published',
            'review_status'=>'approved',
            'published_at'=>now(),
        ]);
    }

    private function term(Property $property, string $payer): PropertySaiTerm
    {
        return PropertySaiTerm::query()->create([
            'property_id'=>$property->id,
            'version'=>1,
            'advertiser_type'=>'owner',
            'purpose'=>'sale',
            'source_mode'=>'owner_fixed',
            'requested_broker_rate_percent'=>null,
            'sai_rate_percent'=>1,
            'payer'=>$payer,
            'calculation_basis'=>'final_sale_value',
            'platform_share_percent'=>100,
            'broker_share_percent'=>0,
            'platform_terms_status'=>'not_required',
            'platform_terms_accepted_at'=>null,
            'platform_terms_rejected_at'=>null,
            'created_by_user_id'=>$property->user_id,
        ]);
    }
}
