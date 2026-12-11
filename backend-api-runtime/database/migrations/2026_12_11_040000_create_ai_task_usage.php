<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_task_usage', function (Blueprint $table): void {
            $table->date('day');
            $table->string('task', 32);
            $table->string('model', 88);
            $table->string('outcome', 48);
            foreach (['requests', 'metered_requests', 'input_tokens', 'output_tokens', 'thinking_tokens',
                'audio_input_tokens', 'first_chunks', 'first_chunk_ms', 'duration_ms'] as $metric) {
                $table->unsignedBigInteger($metric)->default(0);
            }
            $table->primary(['day', 'task', 'model', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_task_usage');
    }
};
