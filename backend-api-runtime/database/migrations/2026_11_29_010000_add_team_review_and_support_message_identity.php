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
        });
        // Preserve the actual historic messages and their case IDs, including existing notification links.
        DB::table('support_cases as c')->join('properties as p','p.id','=','c.target_id')
            ->join('support_tasks as t', function ($join): void {
                $join->on('t.source_id','=','p.id')->where('t.source_type','listing_review');
            })->where('c.target_type','listing')->where('c.reason_code','decision_review')
            ->whereColumn('c.requester_user_id','p.user_id')->where('p.review_status','returned_for_correction')
            ->select('c.id','t.id as task_id')->orderBy('c.id')->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('support_cases')->where('id',$row->id)->update(['review_task_id'=>$row->task_id]);
                    DB::table('support_tasks')->where('source_type','support_ticket')->where('source_id',$row->id)
                        ->update(['source_type'=>'archived_correction']);
                }
            }, 'c.id','id');
    }

    public function down(): void
    {
        DB::table('support_tasks')->where('source_type','archived_correction')->update(['source_type'=>'support_ticket']);
        Schema::table('support_cases', fn (Blueprint $table) => $table->dropConstrainedForeignId('review_task_id'));
        Schema::table('support_case_messages', function (Blueprint $table): void {
            $table->dropUnique('case_actor_message_key');
            $table->dropColumn('client_key');
        });
        Schema::table('support_team_members', fn (Blueprint $table) => $table->dropColumn(['review_listings','review_payments','review_reports']));
    }
};
