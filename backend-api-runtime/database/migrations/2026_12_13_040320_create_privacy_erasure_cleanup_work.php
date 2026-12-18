<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('privacy_erasure_cleanup_work', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('receipt_id')->constrained('account_erasure_receipts')->restrictOnDelete();
            $table->string('resource', 32);
            $table->string('status', 16)->default('pending');
            $table->string('cursor', 40)->nullable();
            $table->string('protected_asset_path', 500)->nullable();
            $table->boolean('scan_blocked')->default(false);
            $table->unsignedInteger('purged_count')->default(0);
            $table->unsignedInteger('failure_count')->default(0);
            $table->string('approval_reference', 160)->nullable();
            $table->timestampTz('next_run_at');
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();
            $table->unique(['receipt_id', 'resource']);
            $table->index(['resource', 'completed_at', 'next_run_at']);
        });

        Schema::table('privacy_retention_holds', function (Blueprint $table): void {
            $table->string('release_authority_reference', 120)->nullable();
        });

        if (DB::getDriverName() !== 'pgsql') return;
        DB::statement('ALTER TABLE public.privacy_erasure_cleanup_work ENABLE ROW LEVEL SECURITY');
        foreach (['PUBLIC', 'anon', 'authenticated'] as $role) {
            if ($role !== 'PUBLIC' && !DB::table('pg_roles')->where('rolname', $role)->exists()) continue;
            DB::statement("REVOKE ALL ON TABLE public.privacy_erasure_cleanup_work FROM $role");
            DB::statement("REVOKE ALL ON SEQUENCE public.privacy_erasure_cleanup_work_id_seq FROM $role");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_erasure_cleanup_work');
        Schema::table('privacy_retention_holds', function (Blueprint $table): void {
            $table->dropColumn('release_authority_reference');
        });
    }
};
