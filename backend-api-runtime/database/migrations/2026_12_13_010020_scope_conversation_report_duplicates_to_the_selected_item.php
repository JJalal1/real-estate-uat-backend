<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table): void {
            $table->unsignedBigInteger('reported_message_id')->nullable();
        });
        DB::statement("CREATE UNIQUE INDEX conversation_reports_one_active_target ON conversation_reports
            (thread_id, reporter_user_id, COALESCE(reported_message_id, 0)) WHERE status IN ('open', 'under_review')");
        DB::statement('DROP INDEX conversation_reports_one_active');
    }

    public function down(): void
    {
        $multipleTargets = DB::table('conversation_reports')->select('thread_id', 'reporter_user_id')
            ->whereIn('status', ['open', 'under_review'])->groupBy('thread_id', 'reporter_user_id')
            ->havingRaw('COUNT(*) > 1')->first();
        if ($multipleTargets !== null) {
            throw new RuntimeException('Review open reports before restoring conversation-wide deduplication.');
        }
        DB::statement("CREATE UNIQUE INDEX conversation_reports_one_active ON conversation_reports
            (thread_id, reporter_user_id) WHERE status IN ('open', 'under_review')");
        DB::statement('DROP INDEX conversation_reports_one_active_target');
        Schema::table('conversation_reports', fn (Blueprint $table) => $table->dropColumn('reported_message_id'));
    }
};
