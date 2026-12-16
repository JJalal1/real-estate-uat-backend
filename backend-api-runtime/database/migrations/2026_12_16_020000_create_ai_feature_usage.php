<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_feature_usage', function (Blueprint $table): void {
            $table->char('scope_key', 64)->primary();
            $table->text('operations');
            $table->timestampTz('expires_at')->index();
        });

        if (DB::getDriverName() !== 'pgsql') return;
        DB::statement('ALTER TABLE public.ai_feature_usage ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON TABLE public.ai_feature_usage FROM PUBLIC');
        foreach (['anon', 'authenticated'] as $role) {
            if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                DB::statement("REVOKE ALL ON TABLE public.ai_feature_usage FROM $role");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_feature_usage');
    }
};
