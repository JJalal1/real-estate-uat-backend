<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listing_videos', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Keep retired storage pointers after the owning draft/listing disappears.
            $table->unsignedBigInteger('draft_id');
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('property_id')->nullable();
            $table->uuid('file_key');
            $table->char('sha256', 64);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('declared_duration_ms');
            $table->string('mime', 32);
            $table->boolean('active')->default(true);
            $table->string('state', 16)->default('issued');
            $table->string('review', 16)->default('pending');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestampTz('reviewed_at')->nullable();
            $table->text('session_uri')->nullable();
            $table->string('generation', 32)->nullable();
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->uuid('work_token')->nullable();
            $table->timestampTz('work_until')->nullable();
            $table->json('renditions')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('retired_at')->nullable();
            $table->timestampTz('cleaned_at')->nullable();
            $table->timestampsTz();
            $table->unique(['draft_id', 'file_key']);
            $table->index(['actor_id', 'active']);
            $table->index(['active', 'cleaned_at', 'retired_at']);
        });
        DB::statement('CREATE UNIQUE INDEX listing_video_active_draft ON listing_videos(draft_id) WHERE active AND property_id IS NULL');
        DB::statement('CREATE UNIQUE INDEX listing_video_active_property ON listing_videos(property_id) WHERE active AND property_id IS NOT NULL');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.listing_videos ENABLE ROW LEVEL SECURITY');
            DB::statement('REVOKE ALL ON TABLE public.listing_videos FROM PUBLIC');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE public.listing_videos FROM $role");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_videos');
    }
};
