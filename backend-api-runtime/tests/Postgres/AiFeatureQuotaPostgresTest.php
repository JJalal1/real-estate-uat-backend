<?php

namespace Tests\Postgres;

use App\Services\AiFeatureQuota;
use App\Services\AiFeatureUsageStore;
use App\Services\AiProviderAccess;
use App\Services\GeminiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\Support\IsolatedAiPostgresTestCase;

class AiFeatureQuotaPostgresTest extends IsolatedAiPostgresTestCase
{
    private int $account;
    private const FEATURES = [
        'smart_search' => 'search', 'semantic_search' => 'embedding_query',
        'voice_transcription' => 'transcribe', 'listing_assistant' => 'listing_extract',
        'listing_description' => 'listing_description', 'property_question' => 'property_question',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantQuota();
        $this->account = random_int(100000000, 999999998);
    }

    public function test_migration_rollback_and_reapply_preserve_private_rls_defaults(): void
    {
        $migration = require database_path('migrations/2026_12_16_020000_create_ai_feature_usage.php');
        $this->admin->beginTransaction();
        try {
            for ($round = 0; $round < 2; $round++) {
                $migration->down();
                $this->assertNull($this->admin->scalar("SELECT to_regclass('public.ai_feature_usage')"));
                $migration->up();
                $this->assertTrue((bool) $this->admin->scalar(
                    "SELECT relrowsecurity FROM pg_class WHERE oid='public.ai_feature_usage'::regclass"));
                $this->assertSame(['scope_key', 'operations', 'expires_at'], $this->admin->table('information_schema.columns')
                    ->where('table_schema', 'public')->where('table_name', 'ai_feature_usage')
                    ->orderBy('ordinal_position')->pluck('column_name')->all());
                $this->assertSame(1, (int) $this->admin->scalar(
                    "SELECT count(*) FROM pg_index WHERE indrelid='public.ai_feature_usage'::regclass AND indisprimary"));
                $this->assertTrue($this->admin->table('pg_indexes')->where('schemaname', 'public')
                    ->where('tablename', 'ai_feature_usage')->where('indexdef', 'like', '%(expires_at)%')->exists());
                $this->assertNull($this->admin->scalar("SELECT pg_get_serial_sequence('public.ai_feature_usage','scope_key')"));
                foreach (['api', 'worker', 'video'] as $scope) {
                    foreach (['SELECT','INSERT','UPDATE','DELETE','TRUNCATE','REFERENCES','TRIGGER','MAINTAIN'] as $privilege) {
                        $this->assertFalse((bool) $this->admin->scalar('SELECT has_table_privilege(?, ?, ?)',
                            [$this->roles[$scope], 'public.ai_feature_usage', $privilege]));
                    }
                }
                foreach (['anon', 'authenticated'] as $role) {
                    if (! $this->admin->table('pg_roles')->where('rolname', $role)->exists()) continue;
                    $this->assertFalse((bool) $this->admin->scalar(
                        "SELECT has_table_privilege(?, 'public.ai_feature_usage', 'SELECT,INSERT,UPDATE,DELETE')
                            OR has_any_column_privilege(?, 'public.ai_feature_usage', 'SELECT,INSERT,UPDATE,REFERENCES')", [$role, $role]));
                }
                $this->assertSame(0, (int) $this->admin->scalar(
                    "SELECT count(*) FROM pg_class c CROSS JOIN LATERAL aclexplode(coalesce(c.relacl,acldefault('r',c.relowner))) a
                    WHERE c.oid='public.ai_feature_usage'::regclass AND a.grantee=0"));
            }
        } finally {
            $this->admin->rollBack();
        }
    }

    public function test_all_six_features_have_independent_five_use_limits_with_real_storage(): void
    {
        config(['gemini.daily_limit' => 1, 'gemini.user_daily_limit' => 1,
            'gemini.task_daily_limits' => array_fill_keys(array_values(self::FEATURES), 1)]);
        foreach (self::FEATURES as $feature => $task) {
            for ($turn = 1; $turn <= 5; $turn++) $this->operation($feature, $turn);
            $this->refused(fn () => $this->operation($feature, 6), 429, 'ai_feature_quota_exceeded');
            $this->operation($feature, 1, account: $this->account + 1);
            $this->assertCount(5, $this->entries($feature));
        }
    }

    public function test_failed_or_local_results_release_the_reservation_and_repeated_operations_complete_once(): void
    {
        $day = now('UTC')->toDateString();
        $before = (int) $this->admin->table('public.ai_daily_usage')->where('day', $day)->value('request_count');
        $this->refused(fn () => $this->operation('smart_search', 1, fail: true), 503, 'synthetic_failure');
        $this->assertSame([], $this->entries('smart_search'));
        $this->operation('smart_search', 1, usable: false);
        $this->assertSame([], $this->entries('smart_search'));
        $this->operation('smart_search', 1);
        $this->refused(fn () => $this->operation('smart_search', 1), 409, 'ai_operation_completed');
        $this->assertCount(1, $this->entries('smart_search'));
        $this->assertSame($before, (int) $this->admin->table('public.ai_daily_usage')->where('day', $day)->value('request_count'));
    }

    public function test_midnight_yemen_resets_completed_uses_and_keeps_the_previous_operation_replay_fence(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-16T23:59:59+03:00'));
        for ($turn = 1; $turn <= 5; $turn++) $this->operation('smart_search', $turn);
        $this->refused(fn () => $this->operation('smart_search', 6), 429, 'ai_feature_quota_exceeded');
        $this->travel(1)->seconds();
        $this->operation('smart_search', 6);
        $this->refused(fn () => $this->operation('smart_search', 1), 409, 'ai_operation_completed');
        $entries = $this->entries('smart_search');
        $this->assertSame(5, count(array_filter($entries, fn ($entry) => $entry['day'] === '2026-12-16')));
        $this->assertSame(1, count(array_filter($entries, fn ($entry) => $entry['day'] === '2026-12-17')));
    }

    public function test_provider_retry_has_two_real_attempt_counters_and_one_completed_user_use(): void
    {
        $this->grantMetrics('api');
        config(['gemini.enabled' => true, 'gemini.key' => 'synthetic-http-fake',
            'gemini.measure_usage' => true, 'gemini.timeout' => 5, 'gemini.repeat_cooldown_seconds' => 0]);
        $this->mock(AiProviderAccess::class)->shouldReceive('authorizeTransfer')->andReturn([$this->account]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 503)->push([
            'candidates' => [['content' => ['parts' => [['text' => '{"set":{},"remove":[]}']]]]],
            'usageMetadata' => ['promptTokenCount' => 12, 'candidatesTokenCount' => 8, 'thoughtsTokenCount' => 2],
        ])]);
        $day = now('UTC')->toDateString();
        $daily = fn () => (int) $this->admin->table('public.ai_daily_usage')->where('day', $day)->value('request_count');
        $tokens = fn () => (int) $this->admin->table('public.ai_task_usage')->where('day', $day)->where('task', 'search')->sum('input_tokens');
        $beforeAttempts = $daily();
        $beforeTokens = $tokens();
        $this->scopeKey('smart_search');
        $this->asRole('api', fn () => $this->inRequest(str_repeat('a', 32),
            fn () => app(AiFeatureQuota::class)->run('smart_search', function () {
                $client = app(GeminiClient::class);
                return $client->forTask('search', fn () => $client->object('Synthetic test', ['query' => 'سؤال اصطناعي'], []));
            })));
        Http::assertSentCount(2);
        $this->assertSame($beforeAttempts + 2, $daily());
        $this->assertSame($beforeTokens + 12, $tokens());
        $this->assertCount(1, $this->entries('smart_search'));
    }

    public function test_api_uses_rls_without_owning_the_table_and_other_workers_have_no_quota_access(): void
    {
        $scope = $this->scopeKey('smart_search');
        $this->asRole('api', function ($connection) use ($scope) {
            $this->assertFalse((bool) $connection->scalar(
                "SELECT has_table_privilege(current_user,'public.ai_feature_usage','SELECT')"));
            $this->assertFalse((bool) $connection->scalar(
                "SELECT has_column_privilege(current_user,'public.ai_feature_usage','scope_key','UPDATE')"));
            $this->denied(fn () => $connection->table('ai_feature_usage')->value('ctid'));
            $this->denied(fn () => $connection->table('ai_feature_usage')->where('scope_key', $scope)->update(['scope_key' => $scope]));
        });
        foreach (['worker', 'video'] as $role) {
            $this->asRole($role, function ($connection) use ($scope) {
                $this->denied(fn () => $connection->table('ai_feature_usage')->first());
                $this->denied(fn () => $connection->table('ai_feature_usage')->insert([
                    'scope_key' => $scope, 'operations' => '[]', 'expires_at' => now()->addDay(),
                ]));
                $this->denied(fn () => $connection->table('ai_feature_usage')->where('scope_key', $scope)->update(['operations' => '[]']));
                $this->denied(fn () => $connection->table('ai_feature_usage')->where('scope_key', $scope)->delete());
            });
        }
        $this->admin->unprepared("DROP POLICY {$this->roles['api']}_insert ON public.ai_feature_usage");
        $this->asRole('api', fn ($connection) => $this->denied(fn () => $connection->table('ai_feature_usage')->insert([
            'scope_key' => $scope, 'operations' => '[]', 'expires_at' => now()->addDay(),
        ])));
    }

    public function test_prune_and_delete_policy_keep_active_rows_and_remove_only_expired_rows(): void
    {
        $expired = $this->scopeKey('smart_search');
        $active = $this->scopeKey('semantic_search');
        $this->admin->table('public.ai_feature_usage')->insert([
            ['scope_key' => $expired, 'operations' => '[]', 'expires_at' => now('UTC')->subSecond()],
            ['scope_key' => $active, 'operations' => '[]', 'expires_at' => now('UTC')->addDay()],
        ]);
        $this->asRole('api', function ($connection) use ($active) {
            $this->assertSame(0, $connection->table('ai_feature_usage')->where('scope_key', $active)->delete());
            $this->assertSame(1, app(AiFeatureUsageStore::class)->prune());
            $this->assertSame(0, app(AiFeatureUsageStore::class)->prune());
        });
        $this->assertFalse($this->admin->table('public.ai_feature_usage')->where('scope_key', $expired)->exists());
        $this->assertTrue($this->admin->table('public.ai_feature_usage')->where('scope_key', $active)->exists());
    }

    public function test_prune_rechecks_expiry_when_another_connection_renews_a_selected_row(): void
    {
        $key = $this->scopeKey('smart_search');
        $this->admin->table('public.ai_feature_usage')->insert([
            'scope_key' => $key, 'operations' => '[]', 'expires_at' => now('UTC')->subSecond(),
        ]);
        $renewed = false;
        $api = $this->connectionAs('api');
        $api->listen(function (\Illuminate\Database\Events\QueryExecuted $query) use ($key, $api, &$renewed) {
            if ($renewed || $query->connectionName !== $api->getName()
                || ! str_starts_with($query->sql, 'select "scope_key"')) return;
            $renewed = true;
            $this->admin->table('public.ai_feature_usage')->where('scope_key', $key)->update(['expires_at' => now('UTC')->addDay()]);
        });
        $this->asRole('api', fn () => $this->assertSame(0, app(AiFeatureUsageStore::class)->prune()));
        $this->assertTrue($renewed);
        $this->assertTrue($this->admin->table('public.ai_feature_usage')->where('scope_key', $key)->exists());
    }

    public function test_twenty_connections_cannot_complete_a_sixth_use(): void
    {
        $this->scopeKey('smart_search');
        $results = $this->concurrent(20);
        $this->assertSame(5, count(array_filter($results, fn ($row) => $row['status'] === 200)));
        $this->assertSame(15, count(array_filter($results, fn ($row) => in_array($row['status'], [409, 429], true))));
        $this->assertCount(5, $this->entries('smart_search'));
        foreach ($this->entries('smart_search') as $entry) $this->assertArrayHasKey('completed_at', $entry);
        $this->operation('semantic_search', 1);
        $this->operation('smart_search', 1, account: $this->account + 1);
    }

    public function test_twenty_connections_replaying_the_same_operation_have_one_completion(): void
    {
        $this->scopeKey('smart_search');
        $results = $this->concurrent(20, repeated: true);
        $this->assertSame(1, count(array_filter($results, fn ($row) => $row['status'] === 200)));
        $this->assertSame(19, count(array_filter($results, fn ($row) => $row['status'] === 409)));
        $this->assertCount(1, $this->entries('smart_search'));
    }

    public function test_concurrent_cancellations_release_all_five_slots(): void
    {
        $this->scopeKey('smart_search');
        $results = $this->concurrent(5, fail: true);
        $this->assertSame(5, count(array_filter($results, fn ($row) => $row['status'] === 503)));
        $this->assertSame([], $this->entries('smart_search'));
        for ($turn = 1; $turn <= 5; $turn++) $this->operation('smart_search', $turn);
        $this->assertCount(5, $this->entries('smart_search'));
    }

    private function scopeKey(string $feature, ?int $account = null): string
    {
        $account ??= $this->account;
        $key = hash_hmac('sha256', "ai-feature-v1:$feature:$account", (string) config('app.key'));
        $this->quotaScopes[] = $key;
        return $key;
    }

    private function entries(string $feature): array
    {
        $value = $this->admin->table('public.ai_feature_usage')->where('scope_key', $this->scopeKey($feature))->value('operations');
        return json_decode($value ?? '[]', true, flags: JSON_THROW_ON_ERROR);
    }

    private function operation(string $feature, int $turn, bool $fail = false, bool $usable = true, ?int $account = null): void
    {
        $account ??= $this->account;
        $this->scopeKey($feature, $account);
        $this->asRole('api', fn () => $this->inRequest(sprintf('%032x', $turn),
            fn () => app(AiFeatureQuota::class)->run($feature, function () use ($feature, $account, $turn, $fail) {
                app(AiFeatureQuota::class)->reserve(self::FEATURES[$feature], $account, hash('sha256', 'fixture '.$turn));
                if ($fail) throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json(['code' => 'synthetic_failure'], 503));
                return 'usable synthetic result';
            }, fn () => $usable)));
    }

    private function concurrent(int $count, bool $repeated = false, bool $fail = false): array
    {
        $directory = sys_get_temp_dir().'/'.$this->prefix.'-barrier';
        $this->assertTrue(mkdir($directory, 0700));
        $processes = [];
        $configuration = config('database.connections.'.$this->adminName);
        $environment = [
            'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'pgsql', 'DB_DATABASE' => 'real_estate_audit', 'DB_URL' => '',
            'DB_HOST' => $configuration['host'], 'DB_PORT' => (string) $configuration['port'],
            'DB_USERNAME' => $configuration['username'], 'DB_PASSWORD' => $configuration['password'],
            'DB_SEARCH_PATH' => 'public,extensions', 'CACHE_STORE' => 'array', 'DB_PERSISTENT' => 'false',
            'GEMINI_ENABLED' => 'false', 'GEMINI_API_KEY' => '', 'PUSH_NOTIFICATIONS_ENABLED' => 'false',
            'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'array',
            'AQARI_AI_PG_TEST_ROLE' => $this->roles['api'],
        ];
        try {
            for ($turn = 1; $turn <= $count; $turn++) {
                $process = new Process([PHP_BINARY, base_path('tests/Support/ai_quota_process.php')], base_path(), $environment);
                $process->setInput(json_encode([
                    'account' => $this->account, 'operation' => sprintf('%032x', $repeated ? 1 : $turn),
                    'fingerprint' => hash('sha256', 'fixture '.($repeated ? 1 : $turn)),
                    'barrier' => $directory, 'slot' => $turn, 'fail' => $fail,
                ], JSON_THROW_ON_ERROR));
                $process->setTimeout(35);
                $process->start();
                $processes[] = $process;
            }
            $deadline = microtime(true) + 20;
            while (count(glob($directory.'/*.ready')) !== $count && microtime(true) < $deadline) usleep(10000);
            $this->assertCount($count, glob($directory.'/*.ready'), 'Each independent SQL connection must reach the barrier.');
            touch($directory.'/go');
            $results = [];
            foreach ($processes as $process) {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());
                $result = json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($this->roles['api'], $result['role']);
                $results[] = $result;
            }
            return $results;
        } finally {
            foreach ($processes as $process) if ($process->isRunning()) $process->stop(1);
            foreach (glob($directory.'/*') as $path) unlink($path);
            rmdir($directory);
        }
    }
}
