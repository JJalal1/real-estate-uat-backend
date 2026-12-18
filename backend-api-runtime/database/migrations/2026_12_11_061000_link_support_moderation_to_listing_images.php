<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->foreignId('property_image_id')->nullable()->index()->constrained('property_images')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('support_moderation_actions', function (Blueprint $table): void {
            $table->dropIndex(['property_image_id']);
            $table->dropConstrainedForeignId('property_image_id');
        });
    }
};
