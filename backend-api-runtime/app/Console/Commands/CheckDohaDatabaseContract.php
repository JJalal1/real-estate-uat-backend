<?php

namespace App\Console\Commands;

use App\Services\DohaPropertyReadContract;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckDohaDatabaseContract extends Command
{
    protected $signature = 'doha:check-database {--scope=migration : migration, api, worker, reminders or video} {--vector}';
    protected $description = 'Verify PostgreSQL versions, RLS and the effective role before accepting traffic';

    private const API_TABLES = [
        'post_erasure_financial_claims' => ['SELECT', 'INSERT', 'UPDATE'],
        'privacy_erasure_cleanup_work' => ['SELECT', 'INSERT', 'UPDATE'],
        'moderation_violations' => ['SELECT', 'INSERT', 'UPDATE'],
        'moderation_enforcement_sanctions' => ['SELECT', 'INSERT', 'UPDATE'],
        'moderation_enforcement_policies' => ['SELECT', 'INSERT'],
        'moderation_enforcement_controls' => ['SELECT', 'UPDATE'],
    ];

    private const PRIVATE_SEQUENCES = [
        'privacy_erasure_cleanup_work_id_seq', 'moderation_violations_id_seq', 'moderation_enforcement_sanctions_id_seq',
    ];

    private const PUSH_READS = [
        'api_tokens' => ['id', 'user_id', 'expires_at'],
        'private_messages' => ['id', 'thread_id', 'sender_user_id'],
    ];

    private const VIDEO_UPDATES = [
        'cloud_task_events' => ['state', 'attempts', 'lease_until', 'run_token', 'finished_at', 'last_failure', 'updated_at'],
        'listing_videos' => ['state', 'attempt', 'work_token', 'work_until', 'renditions', 'duration_ms',
            'session_uri', 'cleaned_at', 'updated_at'],
    ];

    private const DEADLINE_COLUMNS = [
        'moderation_violations' => [
            'SELECT' => ['id', 'user_id', 'points', 'expires_at', 'voided_at', 'enforcement_review_pending_at'],
            'UPDATE' => ['enforcement_review_pending_at'],
        ],
        'moderation_enforcement_sanctions' => [
            'SELECT' => ['id', 'user_id', 'violation_id', 'support_moderation_action_id', 'threshold', 'basis_violation_ids', 'expires_at', 'basis_expires_at', 'ended_at'],
            'UPDATE' => ['basis_expires_at', 'ended_at', 'end_reason'],
        ],
        'support_moderation_actions' => [
            'SELECT' => ['id', 'user_id', 'scope', 'property_id', 'restriction_kind', 'expires_at', 'lifted_at'],
            'UPDATE' => ['lifted_at', 'lifted_automatically', 'lift_reason', 'updated_at'],
        ],
    ];

    public function handle(): int
    {
        $scope = (string) $this->option('scope');
        if (DB::getDriverName() !== 'pgsql' || ! in_array($scope, ['migration', 'api', 'worker', 'reminders', 'video'], true)) {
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
                SELECT 1 FROM pg_attribute c CROSS JOIN LATERAL aclexplode(c.attacl) a
                WHERE c.attrelid=t.oid AND c.attnum > 0 AND NOT c.attisdropped AND a.grantee=0
            ) OR EXISTS (
                SELECT 1 FROM pg_roles r WHERE r.rolname IN ('anon','authenticated')
                AND (has_table_privilege(r.oid, t.oid, 'SELECT, INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER')
                    OR has_any_column_privilege(r.oid, t.oid, 'SELECT, INSERT, UPDATE, REFERENCES'))
            )");
        if ((int) $exposed > 0 || !$this->privateSequencesAreIsolated()) {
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

        if (! $this->featureQuotaRoleIsRestricted($scope)) return false;
        if (in_array($scope, ['worker', 'video'], true)
            && ! app(DohaPropertyReadContract::class)->satisfied($scope)) return false;
        if (!$this->continuationRoleIsRestricted($scope)) return false;
        if ($scope === 'video') return $this->videoRoleIsIsolated($tables);
        if ($scope === 'reminders') return DB::scalar("SELECT has_table_privilege(current_user, 'public.property_platform_receivables', 'SELECT')") === true;
        $required = $scope === 'api'
            ? ['users','properties','api_tokens','account_erasure_receipts','ai_transfer_decisions','listing_videos']
            : ['cloud_task_events','listing_media_uploads'];
        $deliversPush = $scope === 'worker' && config('cloud_events.push') && config('push.enabled');
        if ($deliversPush) $required[] = 'user_push_devices';
        foreach ($required as $table) {
            if (!DB::scalar('SELECT has_table_privilege(current_user, ?, ?)', ["public.$table", 'SELECT'])) return false;
        }
        if ($scope === 'api') {
            if (!config('android_restore.enabled')) return true;
            foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
                if (!DB::scalar('SELECT has_table_privilege(current_user, ?, ?)',
                    ['public.android_restore_credentials', $privilege])) return false;
            }
            return true;
        }

        if (!$this->columnGrant('users', 'id', 'SELECT') || !$this->columnGrant('properties', 'id', 'SELECT')) return false;
        foreach (['account_verification_documents','listing_documents','support_case_files','android_restore_credentials'] as $table) {
            if (!$this->matchesTableGrants($table, [])) return false;
        }
        foreach (self::PUSH_READS as $table => $columns) {
            if (!$this->matchesTableGrants($table, $deliversPush ? ['SELECT' => $columns] : [])) return false;
        }
        return true;
    }

    private function featureQuotaRoleIsRestricted(string $scope): bool
    {
        if ($scope !== 'api') return $this->matchesTableGrants('ai_feature_usage', []);
        $grants = [
            'SELECT' => ['scope_key', 'operations', 'expires_at'],
            'INSERT' => ['scope_key', 'operations', 'expires_at'],
            'UPDATE' => ['operations', 'expires_at'],
            'DELETE' => true,
        ];
        if ($this->matchesTableGrants('ai_feature_usage', $grants)) return true;

        return (! config('gemini.enabled') || ! config('ai_access.private_enabled'))
            && $this->matchesTableGrants('ai_feature_usage', []);
    }

    private function continuationRoleIsRestricted(string $scope): bool
    {
        if ($scope === 'api') {
            foreach (self::API_TABLES as $table => $privileges) {
                if (!$this->matchesTableGrants($table, array_fill_keys($privileges, true))) return false;
            }

            foreach (self::PRIVATE_SEQUENCES as $sequence) {
                if (!DB::scalar("SELECT has_sequence_privilege(current_user, to_regclass(?), 'USAGE')", ['public.'.$sequence])
                    || DB::scalar("SELECT has_sequence_privilege(current_user, to_regclass(?), 'UPDATE')", ['public.'.$sequence])) return false;
            }

            return true;
        }

        $workerDeadlines = $scope === 'worker' && config('cloud_events.moderation');
        foreach ([...array_keys(self::API_TABLES), 'account_erasure_receipts', 'property_financial_disputes'] as $table) {
            $expected = $workerDeadlines ? self::DEADLINE_COLUMNS[$table] ?? [] : [];
            if (!$this->matchesTableGrants($table, $expected)) return false;
        }
        foreach (self::PRIVATE_SEQUENCES as $sequence) {
            if (DB::scalar("SELECT has_sequence_privilege(current_user, to_regclass(?), 'USAGE, SELECT, UPDATE')", ['public.'.$sequence])) return false;
        }

        if ($scope !== 'worker') {
            return $this->matchesTableGrants('private_messages', []) && $this->matchesTableGrants('api_tokens', []);
        }
        foreach (['user_id', 'category', 'released_at'] as $column) {
            if (!$this->columnGrant('privacy_retention_holds', $column, 'SELECT')) return false;
        }
        if (!$workerDeadlines) return true;

        return $this->matchesTableGrants('support_moderation_actions', self::DEADLINE_COLUMNS['support_moderation_actions'])
            && $this->columnGrant('users', 'updated_at', 'UPDATE')
            && !DB::scalar("SELECT has_table_privilege(current_user, 'public.users', 'UPDATE')")
            && $this->columnGrant('market_inventory_state', 'revision', 'UPDATE')
            && DB::scalar("SELECT has_table_privilege(current_user, 'public.user_notifications', 'INSERT')")
            && $this->columnGrant('user_notifications', 'id', 'SELECT')
            && DB::scalar("SELECT has_sequence_privilege(current_user, to_regclass('public.user_notifications_id_seq'), 'USAGE')");
    }

    private function matchesTableGrants(string $table, array $allowed): bool
    {
        $name = 'public.'.$table;
        $columnPrivileges = ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES'];
        foreach ([...$columnPrivileges, 'DELETE', 'TRUNCATE', 'TRIGGER', 'MAINTAIN'] as $privilege) {
            $expected = $allowed[$privilege] ?? false;
            $tableGrant = (bool) DB::scalar('SELECT has_table_privilege(current_user, to_regclass(?), ?)', [$name, $privilege]);
            if ($tableGrant !== ($expected === true)) return false;
            if ($expected === true || !in_array($privilege, $columnPrivileges, true)) continue;
            if ($expected === false) {
                if (DB::scalar('SELECT has_any_column_privilege(current_user, to_regclass(?), ?)', [$name, $privilege])) return false;
                continue;
            }

            $columns = DB::table('pg_attribute')->whereRaw('attrelid = to_regclass(?)', [$name])->where('attnum', '>', 0)
                ->where('attisdropped', false)->whereRaw('has_column_privilege(current_user, attrelid, attnum, ?)', [$privilege])
                ->pluck('attname')->all();
            if (array_diff($columns, $expected) || array_diff($expected, $columns)) return false;
        }

        return true;
    }

    private function columnGrant(string $table, string $column, string $privilege): bool
    {
        return (bool) DB::scalar('SELECT has_column_privilege(current_user, to_regclass(?), ?, ?)', ['public.'.$table, $column, $privilege]);
    }

    private function privateSequencesAreIsolated(): bool
    {
        foreach (self::PRIVATE_SEQUENCES as $sequence) {
            $outside = DB::scalar(<<<'SQL'
SELECT EXISTS (
    SELECT 1 FROM pg_class c WHERE c.oid = to_regclass(?) AND (
        EXISTS (SELECT 1 FROM aclexplode(coalesce(c.relacl, acldefault('s', c.relowner))) acl WHERE acl.grantee = 0)
        OR EXISTS (SELECT 1 FROM pg_roles r WHERE r.rolname IN ('anon','authenticated')
            AND has_sequence_privilege(r.oid, c.oid, 'USAGE, SELECT, UPDATE'))
    )
)
SQL, ['public.'.$sequence]);
            if ($outside) return false;
        }

        return true;
    }

    private function videoRoleIsIsolated(string $tables): bool
    {
        $writes = array_keys(self::VIDEO_UPDATES);
        $reads = ['users', 'properties', 'listing_editor_drafts', 'support_moderation_actions',
            'account_verification_profiles', 'privacy_retention_holds', 'support_cases'];
        foreach (self::VIDEO_UPDATES as $table => $columns) {
            if (!DB::scalar('SELECT has_table_privilege(current_user, ?, ?)', ["public.$table", 'SELECT'])) return false;
            foreach ($columns as $column) {
                if (!$this->columnGrant($table, $column, 'UPDATE')) return false;
            }
        }
        $available = DB::select("WITH tables AS ($tables) SELECT relname FROM tables");
        foreach ($available as $table) {
            if (in_array($table->relname, $writes, true)) {
                $denied = 'INSERT, DELETE, TRUNCATE, REFERENCES, TRIGGER';
            } else {
                $denied = (in_array($table->relname, $reads, true) ? '' : 'SELECT, ').'INSERT, UPDATE, DELETE, TRUNCATE, REFERENCES, TRIGGER';
            }
            if (DB::scalar('SELECT has_table_privilege(current_user, ?, ?)
                OR has_any_column_privilege(current_user, ?, ?)', [
                'public.'.$table->relname, $denied, 'public.'.$table->relname,
                in_array($table->relname, [...$reads, ...$writes], true) ? 'INSERT, REFERENCES' : 'SELECT, INSERT, UPDATE, REFERENCES',
            ])) return false;
        }
        return true;
    }
}
