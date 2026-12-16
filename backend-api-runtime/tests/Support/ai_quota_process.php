<?php

// Child of AiFeatureQuotaPostgresTest, using a disposable loopback database only.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\AiFeatureQuota;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

try {
    $configuration = config('database.connections.'.DB::getDefaultConnection());
    $role = (string) getenv('AQARI_AI_PG_TEST_ROLE');
    if (! app()->environment('testing') || $configuration['driver'] !== 'pgsql'
        || $configuration['database'] !== 'real_estate_audit' || ! empty($configuration['url'])
        || ! in_array($configuration['host'], ['127.0.0.1', 'localhost', '::1'], true)
        || preg_match('/\Aaqari_ai_[0-9a-f]{12}_api\z/', $role) !== 1) {
        throw new RuntimeException('isolated_database_required');
    }
    Http::preventStrayRequests();
    config(['gemini.enabled' => false, 'gemini.key' => '', 'cache.default' => 'array']);
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    if (! is_int($input['account']) || $input['account'] < 1
        || preg_match('/\A[0-9a-f]{32}\z/', $input['operation']) !== 1
        || preg_match('/\A[0-9a-f]{64}\z/', $input['fingerprint']) !== 1
        || dirname($input['barrier']) !== sys_get_temp_dir()
        || ! str_starts_with(basename($input['barrier']), substr($role, 0, -4).'-barrier')
        || ! is_int($input['slot'])) throw new RuntimeException('invalid_test_input');
    DB::unprepared("SET ROLE $role");
    if (DB::scalar('SELECT current_user') !== $role
        || DB::scalar('SELECT rolsuper OR rolbypassrls FROM pg_roles WHERE rolname=current_user')) {
        throw new RuntimeException('restricted_role_required');
    }
    $app->instance('request', \Illuminate\Http\Request::create('/api/ai/search', 'POST'));
    request()->headers->set('X-Aqari-AI-Operation', $input['operation']);
    touch($input['barrier'].'/'.$input['slot'].'.ready');
    $deadline = microtime(true) + 25;
    while (! is_file($input['barrier'].'/go')) {
        if (microtime(true) >= $deadline) throw new RuntimeException('barrier_timed_out');
        usleep(10000);
    }
    try {
        app(AiFeatureQuota::class)->run('smart_search', function () use ($input): string {
            app(AiFeatureQuota::class)->reserve('search', $input['account'], $input['fingerprint']);
            usleep(100000);
            if ($input['fail']) throw new HttpResponseException(response()->json(['code' => 'synthetic_failure'], 503));
            return 'synthetic complete result';
        });
        $result = ['status' => 200, 'code' => 'completed'];
    } catch (HttpResponseException $error) {
        $result = ['status' => $error->getResponse()->getStatusCode(),
            'code' => $error->getResponse()->getData(true)['code'] ?? 'unknown'];
    }
    echo json_encode($result + ['role' => $role], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, json_encode(['error_class' => get_class($error),
        'sqlstate' => $error instanceof \Illuminate\Database\QueryException ? $error->errorInfo[0] ?? null : null],
        JSON_THROW_ON_ERROR).PHP_EOL);
    exit(1);
}
