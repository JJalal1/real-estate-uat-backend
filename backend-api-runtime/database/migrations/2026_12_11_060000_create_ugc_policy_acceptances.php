<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ugc_policy_acceptances', function (Blueprint $table): void {
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('policy_id', 64);
            $table->json('policy');
            $table->string('approval_reference', 160);
            $table->timestampTz('accepted_at');
            $table->primary(['user_id', 'policy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ugc_policy_acceptances');
    }
};
