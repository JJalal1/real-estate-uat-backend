<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cloud_task_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('event_key', 64)->unique();
            $table->string('kind', 40);
            $table->json('payload');
            $table->string('state', 12)->default('pending');
            $table->timestampTz('due_at');
            $table->timestampTz('dispatch_after');
            $table->timestampTz('sent_at')->nullable();
            $table->unsignedInteger('delivery')->default(1);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->uuid('run_token')->nullable();
            $table->timestampTz('lease_until')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->string('last_failure', 60)->nullable();
            $table->timestampsTz();
            $table->index(['state','dispatch_after']);
        });
        Schema::create('listing_media_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Keep cleanup receipts even after erasure or retirement removes the parent.
            $table->unsignedBigInteger('draft_id');
            $table->unsignedBigInteger('actor_id');
            $table->uuid('image_key');
            $table->char('sha256', 64);
            $table->unsignedInteger('size');
            $table->string('mime', 32);
            $table->string('state', 12)->default('issued');
            $table->text('session_uri')->nullable();
            $table->string('generation', 32)->nullable();
            $table->string('original_path', 255)->nullable();
            $table->string('failure', 40)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampsTz();
            $table->unique(['draft_id','image_key']);
            $table->index(['actor_id','state','expires_at']);
        });
        if (DB::getDriverName() === 'pgsql') {
            foreach (['cloud_task_events','listing_media_uploads'] as $table) {
                DB::statement("ALTER TABLE public.$table ENABLE ROW LEVEL SECURITY");
                DB::statement("REVOKE ALL ON TABLE public.$table FROM PUBLIC");
                foreach (['anon','authenticated'] as $role) {
                    if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                        DB::statement("REVOKE ALL ON TABLE public.$table FROM $role");
                    }
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('listing_media_uploads');
        Schema::dropIfExists('cloud_task_events');
    }
};
