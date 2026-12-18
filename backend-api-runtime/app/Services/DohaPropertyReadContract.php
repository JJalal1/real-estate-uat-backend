<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class DohaPropertyReadContract
{
    public const WORKER = [
        'id', 'user_id', 'title', 'description', 'status', 'review_status', 'availability_status',
        'availability_notified_at', 'availability_due_at', 'availability_confirmed_at', 'availability_event_id',
        'purpose', 'property_asset_id', 'created_at', 'published_at', 'updated_at', 'draft_expires_at',
    ];

    public const VIDEO = ['id', 'user_id', 'status', 'review_status', 'availability_status', 'draft_expires_at'];

    /** Inspect the view resolved by this connection's actual search_path and effective role. */
    public function satisfied(string $scope): bool
    {
        $expected = match ($scope) {
            'worker' => self::WORKER,
            'video' => self::VIDEO,
            default => [],
        };
        if ($expected === []) return false;

        $view = DB::selectOne(<<<'SQL'
SELECT c.oid, c.relkind,
       coalesce('security_invoker=true' = ANY(c.reloptions), false) AS invoker,
       pg_has_role(current_user, c.relowner, 'MEMBER') AS owned
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE c.oid = to_regclass('properties') AND n.nspname <> 'public'
SQL);
        if (! $view || $view->relkind !== 'v' || ! $view->invoker || $view->owned) return false;
        if (DB::scalar("SELECT has_table_privilege(current_user, 'public.properties', 'SELECT')")) return false;

        $columns = DB::table('pg_attribute')->where('attrelid', $view->oid)->where('attnum', '>', 0)
            ->where('attisdropped', false)->orderBy('attnum')->pluck('attname')->all();
        $base = DB::table('pg_attribute')->whereRaw("attrelid = 'public.properties'::regclass")
            ->where('attnum', '>', 0)->where('attisdropped', false)
            ->whereRaw("has_column_privilege(current_user, attrelid, attnum, 'SELECT')")->pluck('attname')->all();
        if (array_diff($expected, $columns) || array_diff($columns, $expected)
            || array_diff($expected, $base) || array_diff($base, $expected)) return false;

        try {
            // LIMIT 0 still resolves view columns, base grants and RLS dependencies.
            DB::select('SELECT id FROM properties WHERE draft_expires_at IS NULL OR draft_expires_at > CURRENT_TIMESTAMP LIMIT 0');
        } catch (QueryException) {
            return false;
        }

        return true;
    }
}
