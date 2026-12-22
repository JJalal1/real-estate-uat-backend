<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('infrastructure_providers', function (Blueprint $t): void {
            $t->id(); $t->string('key', 40)->unique(); $t->string('name', 100);
            $t->string('billing_parent', 40)->nullable(); $t->string('sync_status', 40)->default('not_configured');
            $t->string('status_code', 80)->nullable(); $t->timestampTz('last_synced_at')->nullable();
            $t->timestampTz('last_usage_at')->nullable(); $t->timestampTz('last_cost_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('infrastructure_records', function (Blueprint $t): void {
            $t->id(); $t->foreignId('provider_id')->constrained('infrastructure_providers')->cascadeOnDelete();
            $t->string('kind', 24); $t->string('external_id', 180); $t->string('title', 240);
            $t->string('account_ref', 120)->nullable(); $t->string('project_ref', 120)->nullable();
            $t->string('environment', 24)->default('shared'); $t->string('platform', 24)->default('shared');
            $t->string('service_key', 180)->nullable(); $t->string('subscription_ref', 180)->nullable();
            $t->string('status', 50)->nullable(); $t->string('billing_method', 40)->nullable();
            $t->string('currency', 3)->nullable();
            foreach (['cost','credit','invoice_due','paid','quantity'] as $column) $t->decimal($column, 24, 8)->nullable();
            $t->string('unit', 60)->nullable(); $t->boolean('estimated')->default(false);
            $t->date('period_start'); $t->date('period_end'); $t->timestampTz('occurred_at')->nullable();
            $t->timestampTz('source_updated_at')->nullable(); $t->string('source', 200);
            $t->json('details')->nullable();
            $t->string('receipt_disk', 40)->nullable(); $t->string('receipt_path')->nullable();
            $t->char('receipt_sha256', 64)->nullable(); $t->string('receipt_mime', 80)->nullable();
            $t->timestampsTz(); $t->unique(['provider_id','kind','external_id']);
            $t->index(['provider_id','period_start','period_end']); $t->index(['environment','platform','kind']);
        });
        Schema::create('infrastructure_sync_runs', function (Blueprint $t): void {
            $t->id(); $t->foreignId('provider_id')->constrained('infrastructure_providers')->cascadeOnDelete();
            $t->string('status', 40); $t->string('status_code', 80)->nullable();
            $t->date('period_start'); $t->date('period_end'); $t->unsignedInteger('record_count')->default(0);
            $t->timestampsTz();
        });
        Schema::create('infrastructure_invitations', function (Blueprint $t): void {
            $t->uuid('id')->primary(); $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->char('token_hash', 64); $t->string('iap_subject', 240); $t->timestampTz('expires_at');
            $t->unsignedSmallInteger('attempts')->default(0); $t->timestampTz('consumed_at')->nullable();
            $t->timestampTz('revoked_at')->nullable(); $t->boolean('claim_owner')->default(false); $t->timestampsTz();
        });
        Schema::create('infrastructure_read_sessions', function (Blueprint $t): void {
            $t->id(); $t->foreignId('api_token_id')->unique()->constrained('api_tokens')->cascadeOnDelete();
            $t->foreignUuid('invitation_id')->constrained('infrastructure_invitations')->cascadeOnDelete();
            $t->timestampTz('expires_at'); $t->timestampsTz();
        });
        DB::table('permissions')->insertOrIgnore(['key'=>'infrastructure.billing.read', 'name_ar'=>'قراءة بنية المنصة والفوترة', 'name_en'=>'Read platform infrastructure and billing', 'scope'=>'infrastructure', 'created_at'=>now(), 'updated_at'=>now()]);
        if (DB::getDriverName() === 'pgsql') {
            foreach (['infrastructure_providers','infrastructure_records','infrastructure_sync_runs','infrastructure_invitations','infrastructure_read_sessions'] as $table) {
                DB::statement("ALTER TABLE public.$table ENABLE ROW LEVEL SECURITY");
                DB::statement("REVOKE ALL ON TABLE public.$table FROM PUBLIC");
                foreach (['anon','authenticated'] as $role) if (DB::table('pg_roles')->where('rolname',$role)->exists()) DB::statement("REVOKE ALL ON TABLE public.$table FROM $role");
            }
        }
    }
    public function down(): void
    {
        if (DB::getDriverName()==='pgsql') {
            foreach (['infrastructure_providers','infrastructure_records','infrastructure_sync_runs'] as $table) {
                DB::statement('DROP VIEW IF EXISTS aqari_prod_reminder_view.'.$table);
            }
        }
        foreach (['infrastructure_read_sessions','infrastructure_invitations','infrastructure_sync_runs','infrastructure_records','infrastructure_providers'] as $table) Schema::dropIfExists($table);
        // An assigned permission may outlive a rollback; do not erase role history.
    }
};
