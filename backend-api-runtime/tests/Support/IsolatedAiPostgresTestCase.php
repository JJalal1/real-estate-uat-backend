<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

abstract class IsolatedAiPostgresTestCase extends TestCase
{
    protected Connection $admin;
    protected string $adminName;
    protected string $prefix;
    protected array $roles = [];
    private array $connections = [];
    private array $inserted = [];
    protected array $quotaScopes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->adminName = DB::getDefaultConnection();
        $configuration = config('database.connections.'.$this->adminName);
        $this->assertSame('pgsql', $configuration['driver']);
        $this->assertSame('real_estate_audit', $configuration['database']);
        $this->assertEmpty($configuration['url'] ?? null);
        $this->assertContains($configuration['host'], ['127.0.0.1', '::1', 'localhost']);
        $this->admin = DB::connection($this->adminName);
        $this->assertSame('real_estate_audit', $this->admin->getDatabaseName());
        $version = (int) $this->admin->scalar("SELECT current_setting('server_version_num')");
        $this->assertGreaterThanOrEqual(170000, $version);
        $this->assertLessThan(180000, $version);
        $this->assertSame(0, $this->admin->transactionLevel());
        Http::preventStrayRequests();
        config(['app.key' => 'synthetic-ai-postgres-tests', 'cache.default' => 'array',
            'gemini.enabled' => false, 'gemini.key' => '', 'cloud_events.dispatch' => false,
            'push.enabled' => false, 'cloud_events.push' => false]);
        $this->prefix = 'aqari_ai_'.bin2hex(random_bytes(6));
        foreach (['api', 'worker', 'video'] as $scope) {
            $role = $this->prefix.'_'.$scope;
            $this->admin->unprepared("CREATE ROLE $role NOLOGIN NOSUPERUSER NOBYPASSRLS NOCREATEROLE NOCREATEDB NOREPLICATION NOINHERIT");
            $this->roles[$scope] = $role;
            $this->admin->unprepared("GRANT USAGE ON SCHEMA public TO $role");
            $this->admin->unprepared("CREATE SCHEMA $role");
            $this->admin->unprepared("GRANT USAGE ON SCHEMA $role TO $role");
        }
    }

    protected function connectionAs(string $scope, string $lane = 'main'): Connection
    {
        $role = $this->roles[$scope];
        $name = $role.'_'.$lane;
        if (! isset($this->connections[$name])) {
            $configuration = config('database.connections.'.$this->adminName);
            $configuration['search_path'] = $role.',public,extensions';
            $configuration['options'] = [];
            config(['database.connections.'.$name => $configuration]);
            $connection = DB::connection($name);
            $connection->unprepared("SET ROLE $role");
            $this->assertSame($role, $connection->scalar('SELECT current_user'));
            $this->assertFalse((bool) $connection->scalar(
                'SELECT rolsuper OR rolbypassrls OR rolcreatedb OR rolcreaterole OR rolreplication FROM pg_roles WHERE rolname=current_user'));
            $this->assertSame(0, (int) $connection->scalar(
                "SELECT count(*) FROM pg_class WHERE relkind IN ('r','p') AND relowner = current_user::regrole"));
            $this->connections[$name] = $connection;
        }
        return $this->connections[$name];
    }

    protected function asRole(string $scope, Closure $work): mixed
    {
        $connection = $this->connectionAs($scope);
        $previous = DB::getDefaultConnection();
        DB::setDefaultConnection($connection->getName());
        try {
            return $work($connection);
        } finally {
            DB::setDefaultConnection($previous);
        }
    }

    protected function grantRead(string $scope, string $table, array $columns): void
    {
        $role = $this->roles[$scope];
        $fields = implode(', ', $columns);
        $this->admin->unprepared("GRANT SELECT ($fields) ON public.$table TO $role");
        $this->admin->unprepared("CREATE VIEW $role.$table WITH (security_invoker=true) AS SELECT $fields FROM public.$table");
        $this->admin->unprepared("GRANT SELECT ON $role.$table TO $role");
        $this->admin->unprepared("CREATE POLICY {$role}_read ON public.$table FOR SELECT TO $role USING (true)");
    }

    protected function grantQuota(): void
    {
        $role = $this->roles['api'];
        $this->admin->unprepared("GRANT SELECT (scope_key,operations,expires_at), INSERT (scope_key,operations,expires_at),
            UPDATE (operations,expires_at), DELETE ON public.ai_feature_usage TO $role");
        $this->admin->unprepared("CREATE POLICY {$role}_read ON public.ai_feature_usage FOR SELECT TO $role USING (true)");
        $this->admin->unprepared("CREATE POLICY {$role}_insert ON public.ai_feature_usage FOR INSERT TO $role WITH CHECK (true)");
        $this->admin->unprepared("CREATE POLICY {$role}_update ON public.ai_feature_usage FOR UPDATE TO $role USING (true) WITH CHECK (true)");
        $this->admin->unprepared("CREATE POLICY {$role}_delete ON public.ai_feature_usage FOR DELETE TO $role USING (expires_at <= CURRENT_TIMESTAMP)");
    }

    protected function grantMetrics(string $scope): void
    {
        $role = $this->roles[$scope];
        $this->admin->unprepared("GRANT SELECT (day,request_count), INSERT (day,request_count), UPDATE (request_count)
            ON public.ai_daily_usage TO $role");
        $metrics = 'requests,metered_requests,input_tokens,output_tokens,thinking_tokens,audio_input_tokens,first_chunks,first_chunk_ms,duration_ms';
        $this->admin->unprepared("GRANT SELECT (day,task,model,outcome,$metrics), INSERT (day,task,model,outcome,$metrics), UPDATE ($metrics)
            ON public.ai_task_usage TO $role");
        foreach (['ai_daily_usage', 'ai_task_usage'] as $table) {
            $this->admin->unprepared("CREATE POLICY {$role}_metrics ON public.$table TO $role USING (true) WITH CHECK (true)");
        }
    }

    protected function insert(string $table, array $values): int|string
    {
        if (isset($values['id'])) {
            $id = $values['id'];
            $this->admin->table('public.'.$table)->insert($values);
        } else {
            $id = $this->admin->table('public.'.$table)->insertGetId($values);
        }
        $this->inserted[] = [$table, $id];
        return $id;
    }

    protected function denied(Closure $work): void
    {
        try {
            $work();
        } catch (QueryException $error) {
            $this->assertSame('42501', $error->errorInfo[0] ?? null);
            return;
        }
        $this->fail('Expected restricted-role permission denial.');
    }

    protected function refused(Closure $work, int $status, string $code): void
    {
        try {
            $work();
        } catch (HttpResponseException $error) {
            $this->assertSame($status, $error->getResponse()->getStatusCode());
            $this->assertSame($code, $error->getResponse()->getData(true)['code'] ?? null);
            return;
        }
        $this->fail('Expected an AI operation refusal.');
    }

    protected function inRequest(string $operation, Closure $work): mixed
    {
        $previous = app('request');
        $request = Request::create('/api/ai/search', 'POST');
        $request->headers->set('X-Aqari-AI-Operation', $operation);
        app()->instance('request', $request);
        try {
            return $work();
        } finally {
            app()->instance('request', $previous);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->admin)) {
                DB::setDefaultConnection($this->adminName);
                while ($this->admin->transactionLevel() > 0) $this->admin->rollBack();
                foreach ($this->connections as $name => $connection) DB::purge($name);
                if ($this->quotaScopes !== []) {
                    $this->admin->table('public.ai_feature_usage')->whereIn('scope_key', $this->quotaScopes)->delete();
                }
                foreach (array_reverse($this->inserted) as [$table, $id]) {
                    $this->admin->table('public.'.$table)->where('id', $id)->delete();
                }
                foreach (array_reverse($this->roles) as $role) {
                    $this->admin->unprepared("DROP SCHEMA $role CASCADE");
                    $this->admin->unprepared("DROP OWNED BY $role");
                    $this->admin->unprepared("DROP ROLE $role");
                }
            }
        } finally {
            parent::tearDown();
        }
    }
}
