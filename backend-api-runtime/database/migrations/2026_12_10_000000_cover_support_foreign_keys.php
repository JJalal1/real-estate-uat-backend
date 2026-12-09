<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Future deployment must not hold a write-blocking index-build transaction.
    public $withinTransaction = false;

    private const INDEXES = [
        'support_cases' => ['context_property_id', 'source_thread_id'],
        'users' => ['support_publication_hold_case_id'],
        'support_case_files' => ['support_case_message_id'],
        'support_staff_threads' => ['manager_user_id', 'recipient_user_id'],
        'support_staff_messages' => ['sender_user_id', 'support_task_id'],
        'support_moderation_actions' => ['actor_user_id', 'lifted_by_user_id', 'task_id'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::INDEXES as $table => $columns) {
            foreach ($columns as $column) {
                $name = $this->indexName($table, $column);
                DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS "'.$name.'" ON public."'.$table.'" ("'.$column.'")');
            }
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::INDEXES as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS public."'.$this->indexName($table, $column).'"');
            }
        }
    }

    private function indexName(string $table, string $column): string
    {
        return 'doha_fk_'.substr(hash('sha256', $table.'.'.$column), 0, 20);
    }
};
