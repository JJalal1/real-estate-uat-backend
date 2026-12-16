<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

class AiFeatureUsageStore
{
    private const TABLE = 'ai_feature_usage';

    /** The lock covers each ledger transition. Provider calls run outside the transaction. */
    public function change(string $scope, Closure $change, ?CarbonInterface $expires = null): bool
    {
        return DB::transaction(function () use ($scope, $change, $expires): bool {
            $values = [];
            if ($expires !== null) {
                $values['expires_at'] = $expires->copy()->utc();
                DB::table(self::TABLE)->insertOrIgnore([
                    'scope_key' => $scope, 'operations' => '[]',
                ] + $values);
            }
            $record = DB::table(self::TABLE)->where('scope_key', $scope)->lockForUpdate()->first(['operations']);
            if ($record === null) return false;
            $operations = $change(json_decode($record->operations, true, 8, JSON_THROW_ON_ERROR));
            if ($operations === null) return false;

            // first() adds a limit. Keep it off the UPDATE so PostgreSQL uses the scoped key directly.
            return DB::table(self::TABLE)->where('scope_key', $scope)
                ->update(['operations' => json_encode($operations, JSON_THROW_ON_ERROR)] + $values) === 1;
        }, 3);
    }

    public function prune(): int
    {
        $expired = DB::table(self::TABLE)->where('expires_at', '<=', now('UTC'));
        $keys = (clone $expired)->orderBy('expires_at')->limit(500)->pluck('scope_key');
        return $expired->whereIn('scope_key', $keys)->delete();
    }
}
