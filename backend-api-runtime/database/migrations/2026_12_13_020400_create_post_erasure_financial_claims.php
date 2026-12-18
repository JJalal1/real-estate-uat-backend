<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_erasure_financial_claims', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('erasure_receipt_id')->constrained('account_erasure_receipts')->restrictOnDelete();
            $table->foreignId('receivable_id')->constrained('property_platform_receivables')->restrictOnDelete();
            $table->string('purpose', 12);
            $table->char('verification_digest', 64)->unique();
            $table->timestampTz('issued_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->char('intent_digest', 64)->nullable();
            $table->foreignId('payment_id')->nullable()->constrained('property_payments')->restrictOnDelete();
            $table->foreignId('dispute_id')->nullable()->constrained('property_financial_disputes')->restrictOnDelete();
            $table->index('erasure_receipt_id');
            $table->index(['receivable_id', 'dispute_id']);
            $table->index('dispute_id');
            $table->index('payment_id');
        });

        if (DB::getDriverName() !== 'pgsql') return;

        DB::statement('ALTER TABLE public.post_erasure_financial_claims ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON TABLE public.post_erasure_financial_claims FROM PUBLIC');
        foreach (['anon','authenticated'] as $role) {
            if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                DB::statement("REVOKE ALL ON TABLE public.post_erasure_financial_claims FROM $role");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('post_erasure_financial_claims');
    }
};
