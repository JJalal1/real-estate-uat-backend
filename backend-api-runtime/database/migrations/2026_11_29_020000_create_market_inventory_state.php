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
    }

    public function down(): void
    {
        Schema::dropIfExists('market_inventory_state');
    }
};
