<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_erasure_receipts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->timestampTz('erased_at')->index();
        });
        Schema::create('privacy_retention_holds', function (Blueprint $table): void {
            $table->id();
            $table->string('category', 3);
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('authority_reference', 120);
            $table->timestampTz('placed_at');
            $table->timestampTz('released_at')->nullable();
            $table->index(['user_id', 'category', 'released_at']);
        });

        if (DB::getDriverName() !== 'pgsql') return;
        foreach (['account_erasure_receipts', 'privacy_retention_holds'] as $table) {
            DB::statement("ALTER TABLE public.$table ENABLE ROW LEVEL SECURITY");
            DB::statement("REVOKE ALL ON TABLE public.$table FROM PUBLIC");
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE public.$table FROM $role");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('privacy_retention_holds');
        Schema::dropIfExists('account_erasure_receipts');
    }
};
