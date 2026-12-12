<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('android_restore_credentials', function (Blueprint $table): void {
            $table->char('credential_hash', 64)->primary();
            $table->foreignId('api_token_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('security_fingerprint', 64);
            $table->text('public_key_record');
        });

        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->char('restore_security_fingerprint', 64)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE public.android_restore_credentials ENABLE ROW LEVEL SECURITY');
            DB::statement('REVOKE ALL ON TABLE public.android_restore_credentials FROM PUBLIC');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement("REVOKE ALL ON TABLE public.android_restore_credentials FROM $role");
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('android_restore_credentials');
        Schema::table('api_tokens', function (Blueprint $table): void {
            $table->dropColumn('restore_security_fingerprint');
        });
    }
};
