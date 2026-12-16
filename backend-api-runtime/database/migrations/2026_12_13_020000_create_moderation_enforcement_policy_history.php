<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moderation_enforcement_policies', function (Blueprint $table): void {
            $table->unsignedBigInteger('revision')->primary();
            $table->unsignedBigInteger('rules_revision');
            $table->json('rules')->nullable();
            $table->boolean('enabled');
            $table->boolean('emergency_stopped');
            $table->unsignedBigInteger('actor_user_id')->nullable();
            $table->string('change_kind', 30);
            $table->string('reason', 400)->nullable();
            $table->timestamp('created_at');
        });
        Schema::create('moderation_enforcement_controls', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->index();
            $table->foreign('revision')->references('revision')->on('moderation_enforcement_policies');
        });

        DB::table('moderation_enforcement_policies')->insert([
            'revision' => 1, 'rules_revision' => 1, 'enabled' => false, 'emergency_stopped' => false,
            'change_kind' => 'initialized', 'created_at' => now(),
        ]);
        DB::table('moderation_enforcement_controls')->insert(['id' => 1, 'revision' => 1]);

        if (DB::getDriverName() === 'pgsql') {
            foreach (['moderation_enforcement_policies', 'moderation_enforcement_controls'] as $table) {
                DB::statement("ALTER TABLE public.$table ENABLE ROW LEVEL SECURITY");
                DB::statement("REVOKE ALL ON TABLE public.$table FROM PUBLIC");
                foreach (['anon', 'authenticated'] as $role) {
                    if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                        DB::statement("REVOKE ALL ON TABLE public.$table FROM $role");
                    }
                }
            }
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.protect_moderation_enforcement_policy_history() RETURNS trigger
LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
BEGIN
    RAISE EXCEPTION 'moderation enforcement policy history is immutable';
END;
$$;
CREATE TRIGGER moderation_enforcement_policy_history_immutable
BEFORE UPDATE OR DELETE ON public.moderation_enforcement_policies
FOR EACH ROW EXECUTE FUNCTION public.protect_moderation_enforcement_policy_history();
REVOKE ALL ON FUNCTION public.protect_moderation_enforcement_policy_history() FROM PUBLIC;
SQL);
        } elseif (DB::getDriverName() === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $name = strtolower($operation);
                DB::unprepared("CREATE TRIGGER moderation_enforcement_policy_history_{$name}
BEFORE {$operation} ON moderation_enforcement_policies
BEGIN
    SELECT RAISE(ABORT, 'moderation enforcement policy history is immutable');
END;");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('moderation_enforcement_policies')->where('revision', '>', 1)->exists()) {
            throw new RuntimeException('Preserve approved enforcement policy history.');
        }
        Schema::dropIfExists('moderation_enforcement_controls');
        Schema::dropIfExists('moderation_enforcement_policies');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS public.protect_moderation_enforcement_policy_history()');
        }
    }
};
