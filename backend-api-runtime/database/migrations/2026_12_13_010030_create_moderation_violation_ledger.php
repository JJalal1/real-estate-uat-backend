<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FACT_FIELDS = [
        'user_id', 'confirmed_by_user_id', 'content_type', 'content_id', 'source_type', 'source_id',
        'fingerprint', 'content_fingerprint', 'published_evidence', 'severity',
        'policy_version', 'catalog_revision', 'rules_version', 'points', 'confirmed_at', 'expires_at',
    ];

    public function up(): void
    {
        Schema::table('content_moderation_events', function (Blueprint $table): void {
            $table->string('ugc_policy_version', 80)->nullable();
        });

        Schema::create('moderation_violations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('confirmed_by_user_id')->constrained('users');
            $table->string('content_type', 24);
            $table->string('content_id', 64)->nullable();
            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('source_event_id')->nullable()->constrained('content_moderation_events')->nullOnDelete();
            $table->foreignId('support_case_id')->nullable()->constrained('support_cases')->nullOnDelete();
            $table->foreignId('support_action_id')->nullable()->constrained('support_moderation_actions')->nullOnDelete();
            $table->char('fingerprint', 64)->unique();
            $table->char('content_fingerprint', 64)->nullable();
            $table->boolean('published_evidence')->default(false);
            $table->string('severity', 12);
            $table->string('policy_version', 80)->nullable();
            $table->unsignedBigInteger('catalog_revision')->nullable();
            $table->unsignedBigInteger('rules_version')->nullable();
            $table->unsignedSmallInteger('points')->default(0);
            $table->timestamp('confirmed_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('enforcement_checked_at')->nullable();
            $table->timestamp('enforcement_review_pending_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by_user_id')->nullable()->constrained('users');
            $table->foreignId('appeal_case_id')->nullable()->constrained('support_cases')->nullOnDelete();
            $table->string('void_reason', 32)->nullable();
            $table->unique(['source_type', 'source_id']);
            $table->index(['user_id', 'voided_at', 'expires_at']);
            $table->index(['enforcement_checked_at', 'id']);
            $table->index(['enforcement_review_pending_at', 'id'], 'violation_pending_review_index');
            $table->index('support_action_id');
            $table->index('support_case_id');
            $table->index('confirmed_by_user_id');
            $table->index('source_event_id');
            $table->index('voided_by_user_id');
            $table->index('appeal_case_id');
        });

        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->foreignId('verified_violation_id')->nullable()->constrained('moderation_violations')->nullOnDelete();
            $table->index('verified_violation_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.moderation_violations ENABLE ROW LEVEL SECURITY');
            DB::statement('REVOKE ALL ON TABLE public.moderation_violations FROM PUBLIC');
            DB::statement('REVOKE ALL ON SEQUENCE public.moderation_violations_id_seq FROM PUBLIC');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE public.moderation_violations FROM $role");
                    DB::statement("REVOKE ALL ON SEQUENCE public.moderation_violations_id_seq FROM $role");
                }
            }
            $changed = implode(' OR ', array_map(
                fn (string $field) => "OLD.$field IS DISTINCT FROM NEW.$field", self::FACT_FIELDS,
            ));
            DB::unprepared(<<<SQL
CREATE OR REPLACE FUNCTION public.keep_moderation_violation_facts() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog AS \$\$
BEGIN
    IF $changed THEN
        RAISE EXCEPTION 'moderation violation facts are immutable';
    END IF;
    RETURN NEW;
END;
\$\$;
CREATE TRIGGER moderation_violation_facts_immutable BEFORE UPDATE ON public.moderation_violations
FOR EACH ROW EXECUTE FUNCTION public.keep_moderation_violation_facts();
REVOKE ALL ON FUNCTION public.keep_moderation_violation_facts() FROM PUBLIC;
SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            $changed = implode(' OR ', array_map(
                fn (string $field) => "OLD.$field IS NOT NEW.$field", self::FACT_FIELDS,
            ));
            DB::unprepared("CREATE TRIGGER moderation_violation_facts_immutable BEFORE UPDATE ON moderation_violations
WHEN $changed BEGIN SELECT RAISE(ABORT, 'moderation violation facts are immutable'); END;");
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The verified moderation ledger must be retained.');
    }
};
