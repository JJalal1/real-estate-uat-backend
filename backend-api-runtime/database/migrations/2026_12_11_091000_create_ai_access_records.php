<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_review_eligibilities', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->char('region_code', 2);
            $table->string('approval_reference', 120);
            $table->timestampTz('adult_verified_at');
            $table->timestampTz('expires_at');
        });
        Schema::create('ai_transfer_decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 30);
            $table->string('version', 80);
            $table->char('document_sha256', 64);
            $table->string('decision', 10);
            $table->timestampTz('decided_at');
            $table->index(['user_id', 'purpose', 'id']);
        });
        Schema::create('ai_answer_receipts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('surface', 30);
            $table->foreignId('support_case_message_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->foreignId('support_case_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->timestampTz('created_at');
        });

        if (DB::getDriverName() !== 'pgsql') return;
        foreach (['ai_review_eligibilities', 'ai_transfer_decisions', 'ai_answer_receipts'] as $table) {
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
        Schema::dropIfExists('ai_answer_receipts');
        Schema::dropIfExists('ai_transfer_decisions');
        Schema::dropIfExists('ai_review_eligibilities');
    }
};
