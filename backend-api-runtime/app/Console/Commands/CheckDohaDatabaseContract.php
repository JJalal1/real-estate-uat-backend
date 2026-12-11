<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckDohaDatabaseContract extends Command
{
    protected $signature = 'doha:check-database {--scope=migration : migration, api or worker} {--vector}';
    protected $description = 'Verify PostgreSQL versions, RLS and the effective role before accepting traffic';

    public function handle(): int
    {
        $scope = (string) $this->option('scope');
        if (DB::getDriverName() !== 'pgsql' || ! in_array($scope, ['migration', 'api', 'worker'], true)) {
            $this->error('Select a PostgreSQL database and a recognized service scope.');
            return self::FAILURE;
        }
        $server = (int) DB::scalar("SELECT current_setting('server_version_num')");
        $extensions = DB::table('pg_extension')->whereIn('extname', ['postgis', 'vector'])->pluck('extname');
        if ($server < 170000 || $server >= 180000 || ! $extensions->contains('postgis')
            || ($this->option('vector') && ! $extensions->contains('vector'))) {
            $this->error('PostgreSQL 17 and the required spatial/semantic extensions must be present.');
            return self::FAILURE;
        }

        $tables = <<<'SQL'
SELECT c.oid, c.relname, c.relowner, c.relrowsecurity, c.relacl
FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
WHERE n.nspname = 'public' AND c.relkind IN ('r','p')
AND NOT EXISTS (
    SELECT 1 FROM pg_depend d
    WHERE d.classid='pg_class'::regclass AND d.objid=c.oid AND d.deptype='e'
)
SQL;
        $exposed = DB::scalar("WITH tables AS ($tables)
            SELECT count(*) FROM tables t
            WHERE NOT t.relrowsecurity OR EXISTS (
                SELECT 1 FROM aclexplode(coalesce(t.relacl, acldefault('r',t.relowner))) a WHERE a.grantee = 0
            ) OR EXISTS (
                SELECT 1 FROM pg_roles r WHERE r.rolname IN ('anon','authenticated')
                AND has_table_privilege(r.oid, t.oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')
            )");
        if ((int) $exposed > 0) {
            $this->error('At least one application table is outside the required RLS and grant boundary.');
            return self::FAILURE;
        }
        if ($scope !== 'migration' && ! $this->runtimeRoleIsRestricted($scope, $tables)) {
            $this->error('The runtime role lacks required access or has privileges outside its scope.');
            return self::FAILURE;
        }

        $this->info('PostgreSQL version, extensions and database access boundary passed.');
        return self::SUCCESS;
    }

    private function runtimeRoleIsRestricted(string $scope, string $tables): bool
    {
        $privileged = DB::scalar("SELECT rolsuper OR rolbypassrls OR rolcreaterole OR rolreplication OR rolcreatedb
            OR has_schema_privilege(current_user, 'public', 'CREATE') FROM pg_roles WHERE rolname=current_user");
        $owned = DB::scalar("WITH tables AS ($tables)
            SELECT count(*) FROM tables WHERE pg_has_role(current_user, relowner, 'MEMBER')");
        if ($privileged || (int) $owned > 0) return false;

        $required = $scope === 'api'
            ? ['users','properties','api_tokens','account_erasure_receipts','ai_transfer_decisions']
            : ['users','properties','cloud_task_events','listing_media_uploads','user_push_devices'];
        foreach ($required as $table) {
            if (!DB::scalar('SELECT has_table_privilege(current_user, ?, ?)', ["public.$table", 'SELECT'])) return false;
        }
        if ($scope === 'api') return true;

        foreach (['account_verification_documents','listing_documents','support_case_files','private_messages','api_tokens'] as $table) {
            if (DB::scalar('SELECT has_table_privilege(current_user, ?, ?)', ["public.$table", 'SELECT, INSERT, UPDATE, DELETE'])) return false;
        }
        return true;
    }
}
