<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_cases', function (Blueprint $table): void {
            $table->json('evidence_snapshot')->nullable();
        });

        // An in-flight legacy evidence read could overwrite only the status after a group was closed.
        foreach (['completed' => 'resolved', 'rejected' => 'dismissed'] as $taskStatus => $reportStatus) {
            $cases = DB::table('support_cases')
                ->join('support_report_groups', 'support_report_groups.id', '=', 'support_cases.report_group_id')
                ->join('support_tasks', 'support_tasks.source_id', '=', 'support_report_groups.id')
                ->whereNotNull('support_report_groups.closed_at')
                ->where('support_tasks.source_type', 'report')
                ->where('support_tasks.status', $taskStatus)
                ->select('support_cases.id');

            DB::table('conversation_reports')->whereIn('status', ['open', 'under_review'])
                ->whereIn('support_case_id', $cases)->update(['status' => $reportStatus]);
        }
    }

    public function down(): void
    {
        Schema::table('support_cases', function (Blueprint $table): void {
            $table->dropColumn('evidence_snapshot');
        });
    }
};
