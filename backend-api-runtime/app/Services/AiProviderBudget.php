<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AiProviderBudget
{
    public function reserve(string $task, ?int $accountId): bool
    {
        $day = now('UTC')->toDateString();
        try {
            return DB::transaction(function () use ($day, $task, $accountId): bool {
                DB::table('ai_daily_usage')->insertOrIgnore(['day' => $day, 'request_count' => 0]);
                $row = DB::table('ai_daily_usage')->where('day', $day);
                $usage = (clone $row)->lockForUpdate()->first();
                $dailyLimit = (int) config('gemini.daily_limit');
                if (! $usage || $usage->request_count >= $dailyLimit) return false;

                $limits = config('gemini.task_daily_limits');
                if (! is_array($limits)) return false;
                $taskLimit = array_key_exists($task, $limits) ? $limits[$task] : $dailyLimit;
                if (! is_int($taskLimit) || $taskLimit < 0) return false;
                $account = $accountId === null ? null : hash_hmac('sha256', "ai-quota:{$day}:{$accountId}",
                    (string) (config('app.key') ?: config('gemini.key')));
                $counts = $usage->scope_counts === null ? [] : json_decode($usage->scope_counts, true, 8, JSON_THROW_ON_ERROR);
                $next = self::charge($counts, $task, $account, min($dailyLimit, $taskLimit),
                    (int) config('gemini.user_daily_limit'));
                if ($next === null) return false;

                return $row->update([
                    'request_count' => (int) $usage->request_count + 1,
                    'scope_counts' => json_encode($next, JSON_THROW_ON_ERROR),
                ]) === 1;
            }, 3);
        } catch (\Throwable) {
            // Missing/malformed state cannot grant another attempt.
            return false;
        }
    }

    /** Apply both scoped limits as part of the existing locked daily reservation. */
    public static function charge(array $counts, string $task, ?string $account, int $taskLimit, int $userLimit): ?array
    {
        $byTask = $counts['tasks'][$task] ?? 0;
        $byAccount = $account === null ? 0 : ($counts['accounts'][$account] ?? 0);
        if (! is_int($byTask) || $byTask < 0 || $byTask >= $taskLimit ||
            ($account !== null && (! is_int($byAccount) || $byAccount < 0 || $byAccount >= $userLimit))) {
            return null;
        }
        $counts['tasks'][$task] = $byTask + 1;
        if ($account !== null) $counts['accounts'][$account] = $byAccount + 1;

        return $counts;
    }
}
