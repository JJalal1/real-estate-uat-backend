<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversation_reports', function (Blueprint $table): void {
            $table->text('resolution_note')->nullable()->change();
        });
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->text('lift_reason')->nullable();
            $table->text('property_title_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Moderation decision history must be preserved.');
    }
};
