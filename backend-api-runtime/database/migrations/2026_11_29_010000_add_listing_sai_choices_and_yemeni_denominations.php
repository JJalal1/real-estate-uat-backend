<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table) {
            $table->unsignedSmallInteger('sai_policy_version')->default(1);
        });
        Schema::table('property_sai_terms', function (Blueprint $table) {
            $table->unsignedSmallInteger('sai_policy_version')->default(1);
            $table->string('selection_amount_type', 16)->nullable();
            $table->string('selection_currency', 8)->nullable();
            $table->decimal('selection_basis_amount', 16, 2)->nullable();
        });
        // SQLite has no VARCHAR length enforcement. PostgreSQL does, on every leg of settlement.
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE property_sai_terms DROP CONSTRAINT property_sai_terms_amount_type_check');
            DB::statement('ALTER TABLE property_sai_terms ALTER COLUMN fixed_sai_currency TYPE varchar(8)');
            DB::statement(<<<'SQL'
ALTER TABLE property_sai_terms ADD CONSTRAINT property_sai_terms_amount_type_check CHECK (
    (sai_amount_type = 'percentage' AND fixed_sai_amount IS NULL AND fixed_sai_currency IS NULL)
    OR (sai_amount_type = 'fixed' AND fixed_sai_amount IS NOT NULL AND fixed_sai_amount > 0
        AND fixed_sai_currency IS NOT NULL AND (length(fixed_sai_currency) = 3 OR fixed_sai_currency = 'YER_NEW')
        AND advertiser_type IN ('broker','office') AND source_mode = 'broker_custom'
        AND requested_broker_rate_percent IS NULL AND sai_rate_percent = 0))
SQL);
            foreach (['properties', 'broker_deal_outcomes', 'property_payment_methods', 'property_deal_financial_terms',
                'property_payments', 'property_payment_allocations', 'property_manual_payment_confirmations',
                'property_platform_receivables', 'property_payouts', 'property_financial_ledger_lines', 'property_refunds'] as $table) {
                DB::statement("ALTER TABLE $table ALTER COLUMN currency TYPE varchar(8)");
            }
        }
    }

    public function down(): void
    {
        throw new LogicException('Immutable denomination and Sai choices require a forward-compatible migration.');
    }
};
