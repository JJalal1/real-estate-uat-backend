<?php

use App\Services\ContentModeration\CatalogDefaults;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('content_moderation_catalogs', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(1);
            $table->json('surfaces'); $table->json('policies'); $table->timestamps();
        });
        Schema::create('content_moderation_rules', function (Blueprint $table): void {
            $table->id(); $table->string('key', 64)->unique(); $table->string('kind', 16);
            $table->string('category', 32); $table->string('language', 8); $table->text('pattern');
            $table->json('surfaces'); $table->boolean('enabled')->default(true); $table->boolean('evasion')->default(false);
            $table->timestamp('archived_at')->nullable(); $table->timestamps();
            $table->index(['archived_at', 'enabled']);
        });
        Schema::create('content_moderation_events', function (Blueprint $table): void {
            $table->id(); $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('surface', 32); $table->string('action', 16); $table->string('status', 24);
            $table->boolean('is_private')->default(false);
            $table->json('rule_ids'); $table->json('categories'); $table->json('fields');
            $table->string('reason', 64)->nullable(); $table->unsignedBigInteger('catalog_revision')->default(0);
            $table->string('human_decision', 16)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->string('subject_type', 32)->nullable(); $table->unsignedBigInteger('subject_id')->nullable();
            $table->char('expected_subject_hash', 64)->nullable(); $table->char('input_hash', 64)->nullable();
            $table->text('pending_fields')->nullable(); $table->timestamp('resolved_at')->nullable(); $table->timestamps();
            $table->index(['actor_user_id', 'surface', 'status'], 'cm_events_actor_surface_status');
            $table->index(['subject_type', 'subject_id'], 'cm_events_subject');
            $table->index(['is_private', 'status', 'created_at'], 'cm_events_queue');
            $table->index(['created_at', 'surface', 'action'], 'cm_events_statistics');
        });
        Schema::create('content_moderation_review_decisions', function (Blueprint $table): void {
            $table->id(); $table->foreignId('event_id')->constrained('content_moderation_events')->restrictOnDelete();
            // Historical actor identifier, like immutable support history. No
            // ON DELETE SET NULL may rewrite an append-only decision row.
            $table->unsignedBigInteger('reviewer_id')->nullable();
            $table->string('decision', 16); $table->string('reason', 32); $table->unsignedInteger('event_revision');
            $table->timestamp('created_at'); $table->index('event_id'); $table->index('reviewer_id');
        });
        DB::table('content_moderation_catalogs')->insert(['id' => 1, 'revision' => 1,
            'surfaces' => json_encode(CatalogDefaults::surfaces()), 'policies' => json_encode(CatalogDefaults::policies()),
            'created_at' => now(), 'updated_at' => now()]);
        $rules = require resource_path('content_moderation/starter.php');
        foreach ($rules as $rule) DB::table('content_moderation_rules')->insert([
            ...$rule, 'surfaces' => json_encode($rule['surfaces']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (DB::getDriverName() === 'pgsql') {
            // A disposable migrate:fresh drops tables and triggers, but standalone functions survive.
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.prevent_content_moderation_review_mutation() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
    RAISE EXCEPTION 'moderation review history is immutable';
END;
$$;
CREATE TRIGGER content_moderation_decisions_immutable_update BEFORE UPDATE ON public.content_moderation_review_decisions FOR EACH ROW EXECUTE FUNCTION public.prevent_content_moderation_review_mutation();
CREATE TRIGGER content_moderation_decisions_immutable_delete BEFORE DELETE ON public.content_moderation_review_decisions FOR EACH ROW EXECUTE FUNCTION public.prevent_content_moderation_review_mutation();
REVOKE ALL ON FUNCTION public.prevent_content_moderation_review_mutation() FROM PUBLIC;
CREATE OR REPLACE FUNCTION public.protect_content_moderation_event_metadata() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'moderation event metadata is immutable';
    END IF;
    IF ROW(OLD.surface, OLD.action, OLD.is_private, OLD.rule_ids::text, OLD.categories::text, OLD.fields::text, OLD.reason, OLD.catalog_revision, OLD.input_hash)
        IS DISTINCT FROM ROW(NEW.surface, NEW.action, NEW.is_private, NEW.rule_ids::text, NEW.categories::text, NEW.fields::text, NEW.reason, NEW.catalog_revision, NEW.input_hash) THEN
        RAISE EXCEPTION 'moderation event metadata is immutable';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER content_moderation_events_metadata_update BEFORE UPDATE ON public.content_moderation_events FOR EACH ROW EXECUTE FUNCTION public.protect_content_moderation_event_metadata();
CREATE TRIGGER content_moderation_events_metadata_delete BEFORE DELETE ON public.content_moderation_events FOR EACH ROW EXECUTE FUNCTION public.protect_content_moderation_event_metadata();
REVOKE ALL ON FUNCTION public.protect_content_moderation_event_metadata() FROM PUBLIC;
SQL);
            foreach (['content_moderation_catalogs', 'content_moderation_rules', 'content_moderation_events', 'content_moderation_review_decisions'] as $table) {
                DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
                DB::statement("REVOKE ALL ON TABLE $table FROM PUBLIC");
                if ($table !== 'content_moderation_catalogs') DB::statement("REVOKE ALL ON SEQUENCE {$table}_id_seq FROM PUBLIC");
                foreach (['anon', 'authenticated'] as $role) if (DB::select('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE $table FROM $role");
                    if ($table !== 'content_moderation_catalogs') DB::statement("REVOKE ALL ON SEQUENCE {$table}_id_seq FROM $role");
                }
            }
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $operation) DB::unprepared('CREATE TRIGGER content_moderation_decisions_immutable_'.strtolower($operation)
                ." BEFORE $operation ON content_moderation_review_decisions BEGIN SELECT RAISE(ABORT, 'moderation review history is immutable'); END;");
            $changed = implode(' OR ', array_map(fn ($column) => "OLD.$column IS NOT NEW.$column", [
                'surface', 'action', 'is_private', 'rule_ids', 'categories', 'fields', 'reason', 'catalog_revision', 'input_hash',
            ]));
            DB::unprepared("CREATE TRIGGER content_moderation_events_metadata_update BEFORE UPDATE ON content_moderation_events WHEN $changed BEGIN SELECT RAISE(ABORT, 'moderation event metadata is immutable'); END;");
            DB::unprepared("CREATE TRIGGER content_moderation_events_metadata_delete BEFORE DELETE ON content_moderation_events BEGIN SELECT RAISE(ABORT, 'moderation event metadata is immutable'); END;");
        }
    }
    public function down(): void
    {
        Schema::dropIfExists('content_moderation_review_decisions'); Schema::dropIfExists('content_moderation_events');
        Schema::dropIfExists('content_moderation_rules'); Schema::dropIfExists('content_moderation_catalogs');
        if (DB::getDriverName() === 'pgsql') DB::statement('DROP FUNCTION IF EXISTS public.prevent_content_moderation_review_mutation()');
        if (DB::getDriverName() === 'pgsql') DB::statement('DROP FUNCTION IF EXISTS public.protect_content_moderation_event_metadata()');
    }
};
