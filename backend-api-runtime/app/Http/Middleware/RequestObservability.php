<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequestObservability
{
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = hrtime(true);
        $requestId = (string) Str::uuid();
        $request->attributes->set('request_id', $requestId);
        $run = $request->header('X-Aqer-Load-Run', '');
        $profile = app()->environment('staging', 'testing')
            && config('background.synthetic_timing')
            && preg_match('/^phase1-[a-z0-9-]{1,48}$/D', $run) === 1
            && $request->isMethod('GET') && $request->is('api/properties', 'api/marketplace');
        $metrics = null;
        if ($profile || (app()->environment('staging', 'uat', 'testing') && $request->header('X-Aqer-Diagnostics') === 'perf-109')) {
            $metrics = new \App\Services\RequestPerformance(profileQueries: $profile);
            $request->attributes->set(\App\Services\RequestPerformance::ATTRIBUTE, $metrics);
        }

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set('X-Request-ID', $requestId);
        if ($metrics !== null) {
            $appMs = (hrtime(true) - $startedAt) / 1_000_000;
            // PHP entry to middleware completion; excludes Render wake-up,
            // reverse-proxy/Apache queueing, TLS and response-body transfer.
            $phpMs = defined('LARAVEL_START') ? (microtime(true) - LARAVEL_START) * 1000 : $appMs;
            $response->headers->set('Server-Timing', sprintf('app;dur=%.1f, db;dur=%.1f, storage;dur=%.1f, php;dur=%.1f',
                $appMs, $metrics->databaseMs, $metrics->storageMs, $phpMs));
            $response->headers->set('X-Aqer-DB-Queries', (string) $metrics->queries);
            $response->headers->set('X-Aqer-Storage-Requests', (string) $metrics->storageRequests);
            // These diagnostics are deliberately opt-in and UAT-only.
            $response->headers->set('Cache-Control', 'private, no-store');
            if ($profile) {
                // DB time is PDO wall time, including DB round trips. It is not
                // PostgreSQL executor time; compare pg_stat_statements separately.
                Log::info('doha_phase1_timing', [
                    'run' => $run,
                    'request_id' => $requestId,
                    'route' => $request->is('api/marketplace') ? 'marketplace' : ($request->filled('search') ? 'search' : 'properties'),
                    'status' => $response->getStatusCode(),
                    'app_ms' => round($appMs, 3),
                    'db_roundtrip_ms' => round($metrics->databaseMs, 3),
                    'storage_ms' => round($metrics->storageMs, 3),
                    'app_other_ms' => round(max(0, $appMs - $metrics->databaseMs - $metrics->storageMs), 3),
                    'php_bootstrap_ms' => round(max(0, $phpMs - $appMs), 3),
                    'queries' => $metrics->queries,
                    'query_groups' => $metrics->queryGroups,
                ]);
            }
        }

        if ($request->is('api/health') || $request->is('up')) {
            return $response;
        }

        $durationMs = round((hrtime(true) - $startedAt) / 1_000_000, 1);
        $status = $response->getStatusCode();
        $slowThresholdMs = max(250, (int) env('OBSERVABILITY_SLOW_REQUEST_MS', 1500));

        if ($status >= 500 || $durationMs >= $slowThresholdMs) {
            $context = [
                'request_id' => $requestId,
                'method' => $request->getMethod(),
                'path' => '/'.$request->path(),
                'status' => $status,
                'duration_ms' => $durationMs,
            ];

            if ($status >= 500) {
                Log::error('api_request_failed', $context);
            } else {
                Log::warning('api_request_slow', $context);
            }
        }

        return $response;
    }
}
