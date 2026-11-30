<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportModerationAction;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedSupportReportsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporters_count_once_across_targets_and_contacts_only_appear_after_a_real_message(): void
    {
        Storage::fake('local');
        [$owner, $ownerHeaders] = $this->account();
        [$agent, $staff] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        $listing = $this->listing($owner);
        [$reporter, $reporterHeaders] = $this->account();
        $this->post('/api/reports', [
            'target_type' => 'listing', 'target_id' => $listing->id, 'reason' => 'fraud',
            'details' => 'معلومات الإعلان غير صحيحة.', 'attachment' => UploadedFile::fake()->image('evidence.png'),
        ], $reporterHeaders + ['Accept' => 'application/json'])->assertCreated()->assertJsonMissingPath('data');
        $case = SupportCase::query()->where('requester_user_id', $reporter->id)->sole();
        $fileId = DB::table('support_case_files')->value('id');
        $this->report('advertiser', $owner->id, $reporterHeaders);
        $this->postJson('/api/reports', $this->reportBody('listing', $listing->id), $reporterHeaders)
            ->assertConflict()->assertJsonPath('code', 'report_already_received')->assertJsonMissingPath('data');
        $file = "/api/support/cases/{$case->id}/files/$fileId";
        $this->getJson($file, $reporterHeaders)->assertNotFound();
        $this->getJson("/api/support/cases/{$case->id}", $reporterHeaders)->assertNotFound();
        $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(0, 'data');

        for ($i = 0; $i < 4; $i++) {
            [, $headers] = $this->account();
            $this->report('listing', $listing->id, $headers);
        }
        $this->getJson('/api/admin/workspace/tasks?type=report', $staff)->assertOk()->assertJsonCount(0, 'data');
        [, $sixth] = $this->account();
        $this->report('advertiser', $owner->id, $sixth);
        $task = SupportTask::query()->where('source_type', 'report')->sole();
        $base = "/api/admin/workspace/tasks/{$task->id}";
        $this->getJson("$base/reports", $staff)->assertConflict();
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson("$base/reports", $otherStaff)->assertConflict();
        $this->getJson('/api/admin/workspace/tasks?type=report&scope=received', $staff)->assertJsonCount(1, 'data');
        $this->getJson("$base/reports", $staff)->assertOk()->assertJsonPath('data.target.id', $owner->id)
            ->assertJsonPath('data.distinct_reporters', 6)->assertJsonCount(7, 'data.reports')
            ->assertJsonPath('data.reports.0.files.0.id', $fileId);
        $this->getJson("$base/reports/{$case->id}/listing", $staff)->assertOk()->assertJsonPath('data.id', $listing->id);
        $this->getJson("/api/admin/support/cases/{$case->id}/files/$fileId", $staff)->assertOk();
        $this->getJson('/api/admin/workspace/support-messages', $staff)->assertJsonCount(0, 'data');
        $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(0, 'data');
        $this->postJson("/api/admin/support/cases/{$case->id}/reply", ['body' => 'يجب مراسلة المبلّغ من المهمة.'], $staff)
            ->assertNotFound();

        $contact = ['body' => 'نحتاج توضيحًا عن الإعلان.', 'client_key' => (string) Str::uuid()];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->postJson("$base/reports/{$case->id}/contact", $contact, $staff)
                ->assertOk()->assertJsonPath('data.case_id', $case->id);
        }
        $this->getJson('/api/support/cases/mine', $reporterHeaders)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', 'support_ticket');
        $this->getJson("/api/support/cases/{$case->id}", $reporterHeaders)->assertOk()->assertJsonCount(2, 'data.messages');
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/workspace/support-messages', $staff)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer_case_id', $case->id)->assertJsonPath('data.0.source_type', 'report_contact');
        $this->getJson('/api/admin/workspace/tasks?scope=received', $staff)->assertJsonCount(1, 'data');
        $this->assertDatabaseHas('user_notifications', ['type' => 'support_reply', 'entity_id' => $case->id, 'user_id' => $reporter->id]);
        $this->postJson("$base/report-decision", $this->decision('resolve'), $staff)->assertOk();
        $this->report('listing', $listing->id, $reporterHeaders);
        $this->assertSame(1, SupportTask::query()->where('source_type', 'report')->count());
        $this->assertDatabaseHas('support_tasks', ['id' => $task->id, 'status' => 'completed', 'assigned_to_user_id' => $agent->id]);
    }

    public function test_restrictions_hide_the_right_listings_and_expire_without_changing_prior_states(): void
    {
        [$owner, $ownerHeaders] = $this->account();
        [$agent, $staff] = $this->account('support_agent');
        [, $manager] = $this->account('super_admin');
        $one = $this->listing($owner);
        $two = $this->listing($owner);
        $sold = $this->listing($owner);
        $sold->forceFill(['availability_status' => 'sold'])->save();
        for ($i = 0; $i < 6; $i++) {
            [, $reporter] = $this->account();
            $this->report('listing', $one->id, $reporter);
        }
        $taskId = SupportTask::query()->where('source_type', 'report')->sole()->id;
        $base = "/api/admin/workspace/tasks/$taskId";
        $this->postJson("$base/claim", [], $staff)->assertOk();
        $this->getJson("$base/reports", $staff)->assertOk()->assertJsonPath('data.permissions.account', true);
        $permission = DB::table('permissions')->where('key', 'support.moderate_reported_accounts')->value('id');
        $agent->permissionOverrides()->create(['permission_id' => $permission, 'effect' => 'deny']);
        $this->postJson("$base/report-decision", $this->decision('ban_account'), $staff)->assertForbidden();
        $this->postJson("$base/escalate", ['reason' => 'بلاغات تستوجب قرار المدير العام.'], $staff)->assertOk();
        $this->getJson("$base/reports", $manager)->assertOk()->assertJsonPath('data.permissions.account', true);
        $this->postJson("$base/report-decision", $this->decision('ban_listing', ['property_id' => $two->id]), $manager)->assertNotFound();
        $listingEnd = now()->addHour();
        $this->postJson("$base/report-decision", $this->decision('suspend_listing', [
            'property_id' => $one->id, 'expires_at' => $listingEnd->toIso8601String(),
        ]), $manager)->assertOk();
        $this->getJson("/api/properties/{$one->id}")->assertNotFound();
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->getJson("/api/properties/{$sold->id}")->assertNotFound();
        $this->getJson('/api/properties/visible?ids[]='.$one->id.'&ids[]='.$two->id)
            ->assertOk()->assertJsonPath('data.property_ids', [$two->id]);
        $this->travel(61)->minutes();
        $this->getJson("/api/properties/{$one->id}")->assertOk();

        $ban = $this->decision('ban_listing', ['property_id' => $one->id]);
        $this->postJson("$base/report-decision", $ban, $manager)->assertOk();
        $this->postJson("$base/report-decision", $ban, $manager)->assertOk();
        $this->assertSame(2, SupportModerationAction::query()->where('property_id', $one->id)->count());
        $end = now()->addHour();
        $this->postJson("$base/report-decision", $this->decision('suspend_account', ['expires_at' => $end->toIso8601String()]), $manager)->assertOk();
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_MODERATED')->assertJsonPath('reason', 'السبب التجريبي المثبت في المراجعة.');
        $this->postJson('/api/auth/login', ['login' => $owner->email, 'password' => 'Synthetic-passphrase-35'])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED');
        $this->getJson("/api/properties/{$two->id}")->assertNotFound();
        $this->travel(61)->minutes();
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->getJson("/api/properties/{$one->id}")->assertNotFound();
        $this->getJson("/api/properties/{$sold->id}")->assertNotFound();
        $this->postJson("$base/report-decision", $this->decision('ban_account'), $manager)->assertOk();
        $this->getJson('/api/support/cases/mine', $ownerHeaders)->assertForbidden()->assertJsonPath('expires_at', null);
        $this->travel(14)->days();
        $this->getJson("/api/properties/{$two->id}")->assertNotFound();
        $action = SupportModerationAction::query()->where('scope', 'account')->effective()->sole();
        $this->postJson("$base/report-decision", $this->decision('lift', ['moderation_id' => $action->id]), $manager)->assertOk();
        $this->getJson("/api/properties/{$two->id}")->assertOk();
        $this->assertDatabaseHas('properties', ['id' => $sold->id, 'status' => 'published', 'availability_status' => 'sold']);
        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $owner->id, 'entity_type' => 'support_moderation', 'body' => 'السبب التجريبي المثبت في المراجعة.',
        ]);
    }

    public function test_claimed_agent_can_restrict_an_account_but_other_staff_cannot_and_reasons_are_private(): void
    {
        [$advertiser, $owner] = $this->account();
        [, $staff] = $this->account('support_agent');
        [, $otherStaff] = $this->account('support_agent');
        $listing = $this->listing($advertiser);
        for ($i = 0; $i < 6; $i++) {
            [, $reporter] = $this->account();
            $this->report('listing', $listing->id, $reporter);
        }
        $taskId = SupportTask::query()->where('source_type', 'report')->sole()->id;
        $url = "/api/admin/workspace/tasks/$taskId";
        $decision = $this->decision('suspend_account', ['expires_at' => now()->addDay()->toIso8601String()]);
        $this->postJson("$url/report-decision", $decision, $staff)->assertConflict();
        $this->postJson("$url/claim", [], $staff)->assertOk();
        $this->postJson("$url/report-decision", $decision, $otherStaff)->assertConflict();
        $this->postJson("$url/report-decision", $decision, $staff)->assertOk();
        $actionId = SupportModerationAction::query()->sole()->id;
        $this->getJson("/api/support/moderation/$actionId", $otherStaff)->assertNotFound();
        $this->getJson('/api/auth/me', $owner)->assertForbidden()
            ->assertJsonPath('reason', $decision['reason']);
        $this->getJson("/api/properties/{$listing->id}")->assertNotFound()->assertJsonMissingPath('reason');
    }

    public function test_ai_reads_a_support_screenshot_and_keeps_it_on_handoff(): void
    {
        Storage::fake('local');
        config(['gemini.enabled' => true, 'gemini.key' => 'test-only-key', 'gemini.model' => 'gemini-fixture', 'gemini.daily_limit' => 20]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => json_encode([
                'state' => 'answer', 'body' => 'اختر المحافظة من أعلى الشاشة.', 'topic' => 'regions',
            ])]]]]],
        ])]);
        [, $headers] = $this->account();
        $caseId = $this->post('/api/support/interactions', [
            'channel' => 'human',
            'client_key' => (string) Str::uuid(),
            'attachment' => UploadedFile::fake()->image('screenshot.png', 400, 600),
        ], $headers + ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.channel', 'assistant')
            ->assertJsonPath('data.messages.1.body', 'اختر المحافظة من أعلى الشاشة.')
            ->json('data.id');
        Http::assertSent(fn ($http) => data_get($http->data(), 'contents.0.parts.1.inlineData.mimeType') === 'image/jpeg');
        $this->assertDatabaseMissing('support_tasks', ['source_type' => 'support_ticket', 'source_id' => $caseId]);
        $this->postJson("/api/support/cases/$caseId/messages", ['body' => 'ما انحلت المشكلة'], $headers)
            ->assertOk()->assertJsonPath('data.channel', 'human')
            ->assertJsonCount(1, 'data.messages.0.attachments')->assertJsonCount(4, 'data.messages');
        $this->postJson("/api/support/cases/$caseId/handoff", [], $headers)->assertOk()->assertJsonCount(4, 'data.messages');
        $this->assertSame(1, SupportTask::query()->where('source_type', 'support_ticket')->where('source_id', $caseId)->count());
    }

    private function account(string $role = 'registered_user'): array
    {
        $user = User::factory()->create([
            'password' => Hash::make('Synthetic-passphrase-35'), 'account_status' => 'active', 'phone_verified_at' => now(),
        ]);
        $user->roles()->attach(Role::query()->where('key', $role)->firstOrFail()->id);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'test')['plain_text_token'];

        return [$user, ['Authorization' => 'Bearer '.$token]];
    }

    private function listing(User $owner): Property
    {
        return Property::query()->create([
            'user_id' => $owner->id, 'title' => 'إعلان تجريبي', 'type' => 'apartment', 'purpose' => 'sale',
            'price' => 100000, 'currency' => 'YER', 'latitude' => 15.35, 'longitude' => 44.19,
            'address' => 'صنعاء', 'status' => 'published', 'review_status' => 'approved', 'published_at' => now(),
        ]);
    }

    private function report(string $type, int $id, array $headers): void
    {
        $this->postJson('/api/reports', $this->reportBody($type, $id), $headers)->assertCreated();
    }

    private function reportBody(string $type, int $id): array
    {
        return ['target_type' => $type, 'target_id' => $id, 'reason' => 'fraud', 'details' => 'معلومات الإعلان غير صحيحة.'];
    }

    private function decision(string $action, array $more = []): array
    {
        return ['action' => $action, 'reason' => 'السبب التجريبي المثبت في المراجعة.', 'client_key' => (string) Str::uuid()] + $more;
    }
}
