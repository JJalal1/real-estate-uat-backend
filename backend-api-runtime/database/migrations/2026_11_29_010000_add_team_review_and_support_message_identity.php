<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_team_members', function (Blueprint $table): void {
            foreach (['review_listings', 'review_payments', 'review_reports'] as $field) $table->boolean($field)->nullable();
        });
        // Convert only overrides issued by the old team editor. Independent account overrides stay in effect.
        foreach (['listings.moderate' => 'review_listings', 'payments.review' => 'review_payments'] as $key => $field) {
            $permission = DB::table('permissions')->where('key', $key)->value('id');
            $grants = DB::table('user_permission_overrides')->where('permission_id', $permission)
                ->where('reason', 'تفويض مراجعة مهام فريق الدعم');
            foreach ((clone $grants)->get(['user_id', 'effect']) as $grant) {
                if (DB::table('support_team_members')->where('user_id', $grant->user_id)->update([$field => $grant->effect === 'allow'])) {
                    (clone $grants)->where('user_id', $grant->user_id)->delete();
                }
            }
        }
        Schema::table('support_case_messages', function (Blueprint $table): void {
            $table->string('client_key', 90)->nullable();
            $table->unique(['support_case_id', 'actor_user_id', 'client_key'], 'case_actor_message_key');
        });
        Schema::table('support_cases', function (Blueprint $table): void {
            $table->foreignId('review_task_id')->nullable()->constrained('support_tasks')->restrictOnDelete();
            $table->index('review_task_id');
            $table->foreignId('source_thread_id')->nullable()->constrained('message_threads')->nullOnDelete();
        });
        // Preserve the actual historic messages and their case IDs, including existing notification links.
        DB::table('support_cases as c')->join('properties as p','p.id','=','c.target_id')
            ->join('support_tasks as t', function ($join): void {
                $join->on('t.source_id','=','p.id')->where('t.source_type','listing_review');
            })->where('c.target_type','listing')->where('c.reason_code','decision_review')
            ->whereColumn('c.requester_user_id','p.user_id')
            ->select('c.id','c.created_at','c.target_id','p.review_status','t.id as task_id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $decision = DB::table('listing_reviews')->where('listing_id', $row->target_id)
                        ->whereIn('action', ['returned_for_correction','approved','rejected_duplicate','rejected_blocked'])
                        ->where('created_at','<=',$row->created_at)->orderByDesc('created_at')->orderByDesc('id')->first();
                    if ($decision?->action !== 'returned_for_correction') continue;
                    DB::table('support_cases')->where('id',$row->id)->update(['review_task_id'=>$row->task_id]);
                    DB::table('support_tasks')->where('source_type','support_ticket')->where('source_id',$row->id)
                        ->update(['source_type'=>'archived_correction']);
                    $task = DB::table('support_tasks')->find($row->task_id);
                    $metadata = json_decode($task->metadata ?? '{}', true) ?: [];
                    $metadata['conversation_case_id'] = $row->id;
                    DB::table('support_tasks')->where('id',$task->id)->update(['metadata'=>json_encode($metadata)]);
                }
            }, 'c.id','id');

        // Restore the last recorded reviewer only while they still hold this team's review permission.
        DB::table('properties as p')->join('support_tasks as t', fn ($join) =>
            $join->on('t.source_id','=','p.id')->where('t.source_type','listing_review'))
            ->whereIn('p.review_status',['returned_for_correction','submitted'])
            ->whereNull('p.review_assigned_to_user_id')->whereNull('t.assigned_to_user_id')
            ->select('p.id','p.review_status','t.id as task_id','t.support_team_id')
            ->chunkById(200, function ($rows): void {
                $routing = app(\App\Services\SupportTeamRoutingService::class);
                foreach ($rows as $row) {
                    $review = DB::table('listing_reviews')->where('listing_id',$row->id)
                        ->whereIn('action',['returned_for_correction','approved','rejected_duplicate','rejected_blocked'])
                        ->orderByDesc('id')->first();
                    if ($review?->action !== 'returned_for_correction') continue;
                    $waiting = $row->review_status === 'returned_for_correction';
                    $changes = ['status'=>$waiting ? 'waiting_user' : 'needs_followup','completed_at'=>null,
                        'waiting_since'=>$waiting ? $review->created_at : null];
                    $reviewer = $review->actor_user_id ? \App\Models\User::find($review->actor_user_id) : null;
                    if ($reviewer?->isActive() && $routing->eligibleAgents('listing_review')->where('team.id',$row->support_team_id)
                        ->where('member.user_id',$reviewer->id)->exists()) {
                        $changes += ['assigned_to_user_id'=>$reviewer->id,'assigned_to_name_snapshot'=>$reviewer->name,
                            'claimed_at'=>$review->created_at];
                        DB::table('properties')->where('id',$row->id)->update(['review_assigned_to_user_id'=>$reviewer->id,
                            'review_assigned_at'=>$review->created_at]);
                    }
                    DB::table('support_tasks')->where('id',$row->task_id)->update($changes);
                }
            }, 'p.id','id');
    }

    public function down(): void
    {
        DB::table('support_tasks')->where('source_type','archived_correction')->update(['source_type'=>'support_ticket']);
        Schema::table('support_cases', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_thread_id');
            $table->dropConstrainedForeignId('review_task_id');
        });
        Schema::table('support_case_messages', function (Blueprint $table): void {
            $table->dropUnique('case_actor_message_key');
            $table->dropColumn('client_key');
        });
        Schema::table('support_team_members', fn (Blueprint $table) => $table->dropColumn(['review_listings','review_payments','review_reports']));
    }
};
