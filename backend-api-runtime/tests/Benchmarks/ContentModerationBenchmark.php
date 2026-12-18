<?php

// Run only with the documented local testing wrapper. Emits aggregate metrics,
// never user content, dictionary words, credentials or application configuration.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\ContentModerationCatalog;
use App\Services\ContentModeration\CatalogDefaults;
use App\Services\ContentModeration\ContentModerationEngine;
use App\Services\ContentModeration\ContentModerationService;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

if (!app()->environment('testing') || DB::getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
    fwrite(STDERR, "Benchmark requires testing and disposable SQLite :memory:.\n"); exit(2);
}

function cpuMicros(array $usage): int {
    return (int) (($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1_000_000 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']);
}
function measure(string $name, callable $run, int $iterations = 100, int $warmup = 3): array {
    for ($i = 0; $i < $warmup; $i++) $run();
    gc_collect_cycles(); if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
    $initial = memory_get_usage(true); $cpuBefore = cpuMicros(getrusage()); $times = [];
    for ($i = 0; $i < $iterations; $i++) {
        $start = hrtime(true); $run(); $times[] = (hrtime(true) - $start) / 1_000_000;
    }
    sort($times); $usage = getrusage();
    return ['scenario' => $name, 'iterations' => $iterations,
        'p50_ms' => round($times[(int) floor(($iterations - 1) * .50)], 4),
        'p95_ms' => round($times[(int) floor(($iterations - 1) * .95)], 4),
        'max_ms' => round(max($times), 4), 'cpu_ms_per_iteration' => round((cpuMicros($usage) - $cpuBefore) / 1000 / $iterations, 4),
        'total_wall_ms' => round(array_sum($times), 4), 'iterations_per_second' => round(1000 * $iterations / max(.0001, array_sum($times)), 2),
        'php_peak_mib' => round(memory_get_peak_usage(true) / 1048576, 3),
        'php_live_peak_mib' => round(memory_get_peak_usage(false) / 1048576, 3),
        'php_peak_delta_mib' => round(max(0, memory_get_peak_usage(true) - $initial) / 1048576, 3),
        'process_peak_rss_mib' => round(($usage['ru_maxrss'] ?? 0) / 1024, 3)];
}
function syntheticRules(int $count): array {
    $rules = [];
    for ($i = 0; $i < $count; $i++) $rules[] = ['id' => 's'.$i, 'kind' => 'literal', 'pattern' => 'syntheticword'.str_pad((string) $i, 4, '0', STR_PAD_LEFT), 'language' => 'en', 'action' => 'review'];
    return $rules;
}
$starter = require resource_path('content_moderation/starter.php');
$rules = array_map(fn ($r) => ['id' => $r['key'], ...$r, 'action' => $r['kind'] === 'exception' ? 'allow' : CatalogDefaults::policies()['comment'][$r['category']]], $starter);
$clean = str_repeat('شقة جميلة في صنعاء وعدن. Office for rent. ', 12);
$long = str_repeat('شقة نظيفة في عدن. ', 2200);
$engine = new ContentModerationEngine($rules);
$metrics = [];
$metrics[] = measure('starter_compile_cold', fn () => new ContentModerationEngine($rules), 50);
$metrics[] = measure('starter_clean_warm', fn () => $engine->evaluate($clean), 300);
$metrics[] = measure('starter_evasion_warm', fn () => $engine->evaluate('f.u.c.k you باااافضح صورك'), 300);
$metrics[] = measure('starter_long_warm', fn () => $engine->evaluate($long), 30);
foreach ([1000, 5000] as $count) {
    $synthetic = syntheticRules($count); $compiled = new ContentModerationEngine($synthetic);
    $metrics[] = measure($count.'_rules_compile_cold', fn () => new ContentModerationEngine($synthetic), 15);
    $metrics[] = measure($count.'_rules_clean_warm', fn () => $compiled->evaluate($clean), 100);
    $metrics[] = measure($count.'_rules_256_matches', fn () => $compiled->evaluate(str_repeat('syntheticword0001 ', 256)), 100);
}
Artisan::call('migrate:fresh', ['--force' => true]);
Cache::flush(); config(['content_moderation.enabled' => false]);
$service = new ContentModerationService(new ModerationCatalog());
$metrics[] = measure('hard_disabled_inspection', fn () => $service->inspect('comment', ['body' => $clean]), 1000);
$catalog = ContentModerationCatalog::query()->findOrFail(1);
$surfaces = $catalog->surfaces; $surfaces['comment'] = true; $catalog->surfaces = $surfaces; $catalog->save();
config(['content_moderation.enabled' => true]);
$metrics[] = measure('catalog_cold_snapshot_and_compile', function () use ($clean): void {
    Cache::flush(); (new ContentModerationService(new ModerationCatalog()))->inspect('comment', ['body' => $clean]);
}, 30);
$service = new ContentModerationService(new ModerationCatalog()); $service->inspect('comment', ['body' => $clean]);
DB::enableQueryLog(); DB::flushQueryLog();
$service->inspect('comment', ['body' => $clean]); $warmQueries = count(DB::getQueryLog()); DB::disableQueryLog();
$metrics[] = measure('catalog_warm_revision_and_scan', fn () => $service->inspect('comment', ['body' => $clean]), 300);
$metrics[] = measure('catalog_warm_scan_and_metadata_audit', function () use ($service, $clean): void {
    $service->record(null, $service->inspect('comment', ['body' => $clean]));
}, 100);
echo json_encode(['runtime' => PHP_VERSION, 'driver' => 'sqlite_memory', 'starter_rules' => count($rules),
    'clean_text_bytes' => strlen($clean), 'long_text_bytes' => strlen($long), 'warm_catalog_queries_per_inspection' => $warmQueries,
    'notes' => ['Synthetic local CLI; not Cloud Run or phone acceptance.', 'RSS is the cumulative process high-water mark.', 'CPU includes local PHP work only; no remote calls.'],
    'metrics' => $metrics], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
