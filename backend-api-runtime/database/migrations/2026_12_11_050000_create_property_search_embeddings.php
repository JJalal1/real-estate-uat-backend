<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The optional pgvector expression/index is installed independently
        // after approval. The existing application can migrate without it.
        Schema::create('property_search_embeddings', function (Blueprint $table): void {
            $table->foreignId('property_id')->primary()->constrained('properties')->cascadeOnDelete();
            $table->uuid('revision');
            $table->string('model', 80);
            $table->char('fingerprint', 64);
            $table->text('embedding')->nullable();
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('property_search_embeddings');
    }
};
