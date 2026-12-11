<?php

namespace Tests\Feature;

use App\Models\ConversationReport;
use App\Models\MessageThread;
use App\Models\Role;
use App\Models\SupportCase;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\SupportReportEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SupportReportEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_legacy_evidence_uses_only_provably_earlier_messages_in_its_original_thread(): void
    {
        $thread = MessageThread::query()->create(['conversation_key' => 'broker:100:101']);
        $anotherThread = MessageThread::query()->create(['conversation_key' => 'broker:100:102']);
        $receivedAt = now()->startOfSecond();
        $original = $thread->messages()->create(['body' => 'قبل البلاغ', 'created_at' => $receivedAt->copy()->subSecond()]);
        $thread->messages()->create(['body' => 'ترتيب غير مؤكد', 'created_at' => $receivedAt]);
        $thread->messages()->create(['body' => 'بعد البلاغ', 'created_at' => $receivedAt->copy()->addSecond()]);
        $anotherThread->messages()->create(['body' => 'محادثة أخرى', 'created_at' => $receivedAt->copy()->subSecond()]);

        $case = new SupportCase;
        $report = new ConversationReport;
        $report->created_at = $receivedAt;
        $content = SupportReportEvidence::conversationContent($case, $report, $thread);

        $this->assertSame('bounded', $content['evidence']['status']);
        $this->assertNull($content['evidence']['listing']);
        $this->assertSame([$original->id], array_column($content['messages'], 'id'));
        $this->assertSame('قبل البلاغ', $content['messages'][0]['body']);

        $report->created_at = $receivedAt->copy()->subSecond();
        $content = SupportReportEvidence::conversationContent($case, $report, $thread);
        $this->assertSame('unavailable', $content['evidence']['status']);
        $this->assertSame([], $content['messages']);

        $report->created_at = null;
        $content = SupportReportEvidence::conversationContent($case, $report, $thread);
        $this->assertSame('unavailable', $content['evidence']['status']);
        $this->assertSame([], $content['messages']);
    }

    public function test_review_and_intake_repair_closed_legacy_statuses_without_discarding_history(): void
    {
        $target = User::factory()->create();
        $reporter = User::factory()->create();
        $reviewer = User::factory()->create();
        $reporterHeaders = $this->access($reporter);
        $reviewerHeaders = $this->access($reviewer, 'super_admin');

        $reports = [];
        foreach (['completed', 'rejected', 'in_progress'] as $taskStatus) {
            $thread = MessageThread::query()->create(['conversation_key' => 'legacy-'.$taskStatus]);
            foreach ([$reporter, $target] as $participant) {
                $thread->participants()->create(['user_id' => $participant->id, 'user_name_snapshot' => $participant->name]);
            }
            $group = SupportReportGroup::query()->create([
                'reported_user_id' => $target->id,
                'closed_at' => $taskStatus === 'in_progress' ? null : now(),
            ]);
            SupportTask::query()->create([
                'source_type' => 'report', 'source_id' => $group->id, 'subject' => 'مراجعة البلاغات', 'status' => $taskStatus,
                'assigned_to_user_id' => $reviewer->id, 'claimed_at' => now(),
            ]);
            $case = SupportCase::query()->create([
                'reference' => (string) Str::uuid(), 'kind' => 'report', 'subject' => 'بلاغ', 'description' => 'بلاغ قديم',
                'target_type' => 'conversation_thread', 'target_id' => $thread->id, 'sla_due_at' => now(),
            ]);
            $case->forceFill(['report_group_id' => $group->id])->save();
            $reports[$taskStatus] = ConversationReport::query()->create([
                'thread_id' => $thread->id, 'support_case_id' => $case->id, 'reporter_user_id' => $reporter->id,
                'reporter_name_snapshot' => $reporter->name, 'reason_code' => 'other', 'details' => 'بلاغ قديم',
                'status' => 'under_review', 'resolution_note' => 'السبب المحفوظ', 'resolved_at' => $group->closed_at,
            ]);
        }
        $messageId = DB::table('support_case_messages')->insertGetId([
            'support_case_id' => $reports['completed']->support_case_id,
            'actor_role' => 'requester', 'body' => 'بلاغ قديم',
        ]);
        $fileId = DB::table('support_case_files')->insertGetId([
            'support_case_message_id' => $messageId, 'private_path' => 'support-evidence/original.png',
            'name' => 'original.png', 'mime' => 'image/png',
        ]);

        $this->getJson('/api/admin/messages/reports/'.$reports['completed']->id.'/content', $reviewerHeaders)->assertConflict();
        $this->assertDatabaseCount('private_message_access_events', 0);
        $this->postJson('/api/messages/threads/'.$reports['rejected']->thread_id.'/report', [
            'reason' => 'other', 'details' => 'بلاغ جديد بعد إغلاق المراجعة القديمة.',
        ], $reporterHeaders)->assertCreated();

        $this->assertSame('resolved', $reports['completed']->fresh()->status);
        $this->assertSame('dismissed', $reports['rejected']->fresh()->status);
        $this->assertSame('under_review', $reports['in_progress']->fresh()->status);
        $this->assertSame('السبب المحفوظ', $reports['completed']->fresh()->resolution_note);
        $this->assertSame('السبب المحفوظ', $reports['rejected']->fresh()->resolution_note);
        $this->assertSame(1, ConversationReport::query()->where('thread_id', $reports['rejected']->thread_id)->where('status', 'open')->count());
        $this->assertDatabaseHas('support_case_files', ['id' => $fileId, 'support_case_message_id' => $messageId]);
    }

    public function test_private_snapshot_is_not_exposed_by_the_group_or_generic_support_timeline(): void
    {
        config(['ugc_policy.require_private_evidence_purpose' => true]);
        $target = User::factory()->create();
        $reporter = User::factory()->create();
        $reviewer = User::factory()->create();
        $reporterHeaders = $this->access($reporter);
        $reviewerHeaders = $this->access($reviewer, 'super_admin');
        $thread = MessageThread::query()->create(['conversation_key' => 'private-evidence']);
        foreach ([$reporter, $target] as $participant) {
            $thread->participants()->create(['user_id' => $participant->id, 'user_name_snapshot' => $participant->name]);
        }
        $body = 'محتوى تجريبي خاص بالمحادثة';
        $message = $thread->messages()->create(['body' => $body, 'sender_user_id' => $target->id]);
        $this->postJson('/api/messages/threads/'.$thread->id.'/report', [
            'reason' => 'other', 'details' => 'بلاغ تجريبي له أدلة خاصة.', 'message_id' => $message->id,
        ], $reporterHeaders)->assertCreated();

        $report = ConversationReport::query()->sole();
        $case = SupportCase::query()->findOrFail($report->support_case_id);
        $this->assertDatabaseHas('support_case_events', ['support_case_id' => $case->id, 'event' => SupportReportEvidence::CAPTURE_EVENT]);
        $stored = $case->events()->where('event', SupportReportEvidence::CAPTURE_EVENT)->sole();
        $this->assertArrayHasKey('encrypted_snapshot', $stored->metadata);
        $this->assertStringNotContainsString($body, $stored->getRawOriginal('metadata'));
        $task = SupportTask::query()->create([
            'source_type' => 'report', 'source_id' => $case->report_group_id, 'subject' => 'مراجعة البلاغات', 'status' => 'in_progress',
            'assigned_to_user_id' => $reviewer->id, 'claimed_at' => now(),
        ]);
        $base = '/api/admin/workspace/tasks/'.$task->id.'/reports';
        $this->getJson($base, $reviewerHeaders)->assertOk()->assertJsonPath('data.reports.0.evidence', null);
        $content = '/api/admin/messages/reports/'.$report->id.'/content';
        $this->getJson($content, $reviewerHeaders)->assertUnprocessable();
        $this->getJson("$content?purpose=report_review", $reporterHeaders)->assertForbidden();
        $this->getJson("$content?purpose=report_review", $reviewerHeaders)
            ->assertOk()->assertJsonPath('data.messages.0.body', $body);
        $this->assertDatabaseCount('private_message_access_events', 1);
        $this->postJson($base.'/'.$case->id.'/contact', [
            'body' => 'نحتاج بعض المعلومات الإضافية.', 'client_key' => (string) Str::uuid(),
        ], $reviewerHeaders)->assertOk();
        $this->getJson('/api/admin/support/cases/'.$case->id, $reviewerHeaders)->assertOk()
            ->assertJsonMissing(['event' => SupportReportEvidence::CAPTURE_EVENT])->assertJsonMissing(['body' => $body]);
        $this->getJson('/api/support/cases/'.$case->id, $reporterHeaders)->assertOk()
            ->assertJsonMissing(['event' => SupportReportEvidence::CAPTURE_EVENT])->assertJsonMissing(['body' => $body]);
    }

    private function access(User $user, string $role = 'registered_user'): array
    {
        $user->forceFill(['account_status' => 'active', 'phone_verified_at' => now()])->save();
        $user->roles()->attach(Role::query()->where('key', $role)->firstOrFail()->id);
        $token = app(ApiTokenService::class)->issue($user, Request::create('/'), 'test')['plain_text_token'];

        return ['Authorization' => 'Bearer '.$token];
    }
}
