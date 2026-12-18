<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('private_messages', function (Blueprint $table): void {
            // Keyed digest permits idempotent retries after star masking without
            // retaining the unmasked private message in a second location.
            $table->char('moderation_input_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('private_messages', fn (Blueprint $table) => $table->dropColumn('moderation_input_hash'));
    }
};
