<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('property_platform_receivables', function (Blueprint $table): void {
            $table->foreignId('debtor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('debtor_role', 12)->nullable();
            $table->timestampTz('due_at')->nullable()->change();
            $table->index(['debtor_user_id', 'status'], 'property_receivables_debtor_status_idx');
        });

        Schema::table('property_payments', function (Blueprint $table): void {
            $table->char('proof_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('property_payments', fn (Blueprint $table) => $table->dropColumn('proof_sha256'));
        DB::table('property_platform_receivables')->whereNull('due_at')->update(['due_at' => DB::raw('confirmed_direct_at')]);

        Schema::table('property_platform_receivables', function (Blueprint $table): void {
            $table->dropIndex('property_receivables_debtor_status_idx');
            $table->dropConstrainedForeignId('debtor_user_id');
            $table->dropColumn('debtor_role');
            $table->timestampTz('due_at')->nullable(false)->change();
        });
    }
};
