<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->unsignedBigInteger('task_id')->nullable()->change();
            $table->foreignId('financial_receivable_id')->nullable()->constrained('property_platform_receivables')->restrictOnDelete();
            $table->string('restriction_kind', 24)->nullable();
            $table->text('lift_reason')->nullable();
            $table->boolean('lifted_automatically')->default(false);
            $table->index(['financial_receivable_id', 'lifted_at']);
        });
    }

    public function down(): void
    {
        // Rollback is unsafe after an executive restriction is recorded without a support task.
        if (\Illuminate\Support\Facades\DB::table('support_moderation_actions')->whereNull('task_id')->exists()) {
            throw new \RuntimeException('Executive moderation history must be preserved.');
        }
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->dropIndex(['financial_receivable_id', 'lifted_at']);
            $table->dropConstrainedForeignId('financial_receivable_id');
            $table->dropColumn(['restriction_kind', 'lift_reason', 'lifted_automatically']);
            $table->unsignedBigInteger('task_id')->nullable(false)->change();
        });
    }
};
