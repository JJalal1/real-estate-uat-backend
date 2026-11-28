<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_inventory_state', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->unsignedBigInteger('revision');
        });
        DB::table('market_inventory_state')->insert(['id' => 1, 'revision' => 1]);
        if (DB::getDriverName() !== 'pgsql') return;
        DB::statement('ALTER TABLE public.market_inventory_state ENABLE ROW LEVEL SECURITY');
        DB::statement('REVOKE ALL ON TABLE public.market_inventory_state FROM PUBLIC');
        foreach (['anon', 'authenticated'] as $role) {
            if (DB::table('pg_roles')->where('rolname', $role)->exists()) {
                DB::statement("REVOKE ALL ON TABLE public.market_inventory_state FROM $role");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('market_inventory_state');
    }
};
