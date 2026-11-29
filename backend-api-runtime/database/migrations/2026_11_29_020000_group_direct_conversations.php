<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite supports inline REFERENCES on an added nullable column. Adding the constraint
        // separately would rebuild the parent table and cascade-delete its existing children.
        DB::statement('ALTER TABLE message_threads ADD COLUMN direct_thread_id BIGINT REFERENCES message_threads(id) ON DELETE SET NULL');
        Schema::table('message_threads', function (Blueprint $table) {
            $table->index('direct_thread_id');
            $table->string('direct_pair_key', 64)->nullable()->unique();
        });
        // Preserve every source row, frozen agreement term, report scope, message and read cursor.
        // Only two-party marketplace contexts participate. The oldest authorized ID remains the public ID.
        DB::statement(<<<'SQL'
            WITH pairs AS (
                SELECT t.id, MIN(p.user_id) AS first_user, MAX(p.user_id) AS second_user
                FROM message_threads t JOIN message_thread_participants p ON p.thread_id=t.id
                WHERE t.conversation_key LIKE 'listing:%' OR t.conversation_key LIKE 'broker:%'
                GROUP BY t.id HAVING COUNT(*)=2
            ), grouped AS (
                SELECT id, first_user, second_user,
                       MIN(id) OVER (PARTITION BY first_user, second_user) AS canonical_id
                FROM pairs
            )
            UPDATE message_threads SET
                direct_thread_id=CASE WHEN grouped.id<>grouped.canonical_id THEN grouped.canonical_id END,
                direct_pair_key=CASE WHEN grouped.id=grouped.canonical_id
                    THEN CAST(grouped.first_user AS varchar) || ':' || CAST(grouped.second_user AS varchar) END
            FROM grouped WHERE message_threads.id=grouped.id
            SQL);
    }

    public function down(): void
    {
        Schema::table('message_threads', function (Blueprint $table) {
            $table->dropUnique(['direct_pair_key']);
            $table->dropIndex(['direct_thread_id']);
        });
        DB::statement('ALTER TABLE message_threads DROP COLUMN direct_thread_id');
        DB::statement('ALTER TABLE message_threads DROP COLUMN direct_pair_key');
    }
};
