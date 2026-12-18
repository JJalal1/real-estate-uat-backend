<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('properties', function (Blueprint $table): void {
            $table->uuid('availability_event_id')->nullable();
            $table->index(['status','availability_status','availability_notified_at','availability_due_at'], 'property_availability_schedule_due');
        });
        Schema::table('user_push_devices', function (Blueprint $table): void {
            $table->unsignedTinyInteger('protocol_version')->default(1);
            $table->foreignId('api_token_id')->nullable()->constrained('api_tokens')->cascadeOnDelete();
            $table->index('api_token_id');
            $table->index(['platform','installation_hash'], 'push_devices_platform_installation');
        });
    }

    public function down(): void
    {
        Schema::table('user_push_devices', function (Blueprint $table): void {
            $table->dropIndex('push_devices_platform_installation');
            $table->dropIndex(['api_token_id']);
            $table->dropConstrainedForeignId('api_token_id');
            $table->dropColumn('protocol_version');
        });
        Schema::table('properties', function (Blueprint $table): void {
            $table->dropIndex('property_availability_schedule_due');
            $table->dropColumn('availability_event_id');
        });
    }
};
