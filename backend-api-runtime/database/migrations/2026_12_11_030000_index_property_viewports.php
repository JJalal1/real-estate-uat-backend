<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        // A failed concurrent build can leave an invalid index behind.
        $index = DB::selectOne("SELECT CASE WHEN indisvalid THEN 1 ELSE 0 END AS valid
            FROM pg_index WHERE indexrelid = to_regclass('properties_viewport_gix')");
        if ($index !== null && (int) $index->valid === 0) {
            $this->down();
        }
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS properties_viewport_gix
            ON properties USING GIST (ST_SetSRID(ST_MakePoint(longitude, latitude), 4326))');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS properties_viewport_gix');
        }
    }
};
