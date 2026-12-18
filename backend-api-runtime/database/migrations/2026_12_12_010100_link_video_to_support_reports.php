<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['support_cases', 'support_moderation_actions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->uuid('listing_video_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['support_cases', 'support_moderation_actions'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropIndex(['listing_video_id']);
                $table->dropColumn('listing_video_id');
            });
        }
    }
};
