<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->foreignId('listing_comment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('advertiser_rating_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['listing_comment_id', 'lifted_at', 'expires_at'], 'support_action_comment_effective');
            $table->index(['advertiser_rating_id', 'lifted_at', 'expires_at'], 'support_action_rating_effective');
        });
        Schema::create('moderation_enforcement_sanctions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('violation_id')->constrained('moderation_violations')->restrictOnDelete();
            $table->foreignId('support_moderation_action_id')->unique()->constrained()->restrictOnDelete();
            $table->unsignedInteger('policy_revision');
            $table->string('action', 32);
            $table->unsignedInteger('threshold');
            $table->json('basis_violation_ids');
            $table->timestamp('started_at');
            $table->timestamp('expires_at');
            $table->timestamp('basis_expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 24)->nullable();
            $table->unique(['violation_id', 'action'], 'moderation_sanction_episode_action');
            $table->index(['user_id', 'ended_at']);
            $table->index(['ended_at', 'expires_at']);
            $table->index(['ended_at', 'basis_expires_at'], 'moderation_sanction_basis_deadline');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE moderation_enforcement_sanctions ENABLE ROW LEVEL SECURITY');
            DB::statement('REVOKE ALL ON TABLE moderation_enforcement_sanctions FROM PUBLIC');
            DB::statement('REVOKE ALL ON SEQUENCE moderation_enforcement_sanctions_id_seq FROM PUBLIC');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                    DB::statement("REVOKE ALL ON TABLE moderation_enforcement_sanctions FROM $role");
                    DB::statement("REVOKE ALL ON SEQUENCE moderation_enforcement_sanctions_id_seq FROM $role");
                }
            }
        }
    }

    public function down(): void
    {
        if (DB::table('moderation_enforcement_sanctions')->exists()) {
            throw new RuntimeException('Preserve recorded sanctions and their appeal history.');
        }
        Schema::dropIfExists('moderation_enforcement_sanctions');
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->dropIndex('support_action_comment_effective');
            $table->dropIndex('support_action_rating_effective');
            $table->dropConstrainedForeignId('listing_comment_id');
            $table->dropConstrainedForeignId('advertiser_rating_id');
        });
    }
};
