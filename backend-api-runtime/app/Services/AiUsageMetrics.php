<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class AiUsageMetrics
{
    public function record(string $task, string $model, string $outcome, int $elapsed, array $usage = [], ?int $first = null): void
    {
        $day = now('UTC')->toDateString();
        try {
            DB::table('ai_daily_usage')->upsert([['day' => $day, 'request_count' => 1]], ['day'], [
                'request_count' => DB::raw('ai_daily_usage.request_count + excluded.request_count'),
            ]);
        } catch (\Throwable) {
            // A telemetry failure does not invalidate a usable result.
        }
        if (! config('gemini.measure_usage')) return;
        $count = static fn (mixed $v): int => is_int($v) ? max(0, min($v, 10000000)) : 0;
        $audio = 0;
        $details = $usage['promptTokensDetails'] ?? [];
        foreach (is_array($details) ? $details : [] as $part) {
            if (! is_array($part)) continue;
            if (($part['modality'] ?? '') === 'AUDIO') $audio += $count($part['tokenCount'] ?? null);
        }
        $metrics = [
            'requests' => 1, 'metered_requests' => (int) isset($usage['promptTokenCount']),
            'input_tokens' => $count($usage['promptTokenCount'] ?? null),
            'output_tokens' => $count($usage['candidatesTokenCount'] ?? null),
            'thinking_tokens' => $count($usage['thoughtsTokenCount'] ?? null),
            'audio_input_tokens' => $audio, 'first_chunks' => (int) ($first !== null),
            'first_chunk_ms' => $first ?? 0, 'duration_ms' => $elapsed,
        ];
        $key = ['day' => $day, 'task' => $task, 'model' => $model, 'outcome' => $outcome];
        $increments = [];
        foreach (array_keys($metrics) as $metric) {
            $increments[$metric] = DB::raw("ai_task_usage.{$metric} + excluded.{$metric}");
        }
        try {
            DB::table('ai_task_usage')->upsert([$key + $metrics], array_keys($key), $increments);
        } catch (\Throwable) {
            // Metrics are optional. Provider payloads and exceptions can contain private data.
        }
    }
}
