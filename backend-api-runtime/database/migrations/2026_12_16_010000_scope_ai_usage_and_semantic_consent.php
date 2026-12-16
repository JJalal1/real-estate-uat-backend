<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_daily_usage', function (Blueprint $table): void {
            // Same restricted table and legacy global counter. Counts contain only daily HMAC keys.
            $table->text('scope_counts')->nullable();
        });
        Schema::table('property_search_embeddings', function (Blueprint $table): void {
            // Legacy rows stay unbound until the existing queue verifies a current grant.
            $table->unsignedBigInteger('consent_decision_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('property_search_embeddings', fn (Blueprint $table) => $table->dropColumn('consent_decision_id'));
        Schema::table('ai_daily_usage', fn (Blueprint $table) => $table->dropColumn('scope_counts'));
    }
};
