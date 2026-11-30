<?php

namespace Tests\Feature;

use App\Models\ConversationReport;
use App\Models\MessageThread;
use App\Models\SupportCase;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\SupportReportEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_evidence_migration_repairs_closed_legacy_statuses_without_discarding_history(): void
    {
        $target = User::factory()->create();
        $reporter = User::factory()->create();
        $migration = require database_path('migrations/2026_11_30_020000_store_support_report_evidence.php');
        $migration->down();

        $reports = [];
        foreach (['completed', 'rejected', 'in_progress'] as $taskStatus) {
            $thread = MessageThread::query()->create(['conversation_key' => 'legacy-'.$taskStatus]);
            $group = SupportReportGroup::query()->create([
                'reported_user_id' => $target->id,
                'closed_at' => $taskStatus === 'in_progress' ? null : now(),
            ]);
            SupportTask::query()->create([
                'source_type' => 'report', 'source_id' => $group->id, 'subject' => 'مراجعة البلاغات', 'status' => $taskStatus,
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

        $migration->up();

        $this->assertSame('resolved', $reports['completed']->fresh()->status);
        $this->assertSame('dismissed', $reports['rejected']->fresh()->status);
        $this->assertSame('under_review', $reports['in_progress']->fresh()->status);
        $this->assertSame('السبب المحفوظ', $reports['completed']->fresh()->resolution_note);
        $this->assertDatabaseHas('support_case_files', ['id' => $fileId, 'support_case_message_id' => $messageId]);
    }
}
