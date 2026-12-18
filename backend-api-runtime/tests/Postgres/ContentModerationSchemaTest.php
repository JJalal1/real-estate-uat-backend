<?php

namespace Tests\Postgres;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Explicit disposable PostgreSQL security suite, never a production connection. */
class ContentModerationSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('testing', app()->environment());
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('real_estate_audit', DB::connection()->getDatabaseName());
    }

    public function test_every_moderation_table_and_sequence_is_denied_to_direct_client_roles(): void
    {
        $withoutSequence = ['content_moderation_catalogs', 'moderation_enforcement_policies', 'moderation_enforcement_controls'];
        $tables = [...$withoutSequence, 'content_moderation_rules', 'content_moderation_events',
            'content_moderation_review_decisions', 'moderation_violations', 'moderation_enforcement_sanctions'];
        foreach ($tables as $table) {
            $this->assertTrue((bool) DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', ['public.'.$table])->relrowsecurity);
            foreach (['anon', 'authenticated'] as $role) {
                foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'] as $privilege) {
                    $this->assertFalse((bool) DB::selectOne('SELECT has_table_privilege(?, ?, ?) AS allowed', [$role, 'public.'.$table, $privilege])->allowed, "$role $privilege $table");
                }
                if (!in_array($table, $withoutSequence, true)) {
                    $this->assertFalse((bool) DB::selectOne('SELECT has_sequence_privilege(?, ?, ?) AS allowed', [$role, 'public.'.$table.'_id_seq', 'USAGE'])->allowed);
                }
            }
        }
    }

    public function test_review_history_trigger_is_invoker_with_fixed_search_path_and_both_mutation_guards(): void
    {
        $function = DB::selectOne("SELECT prosecdef, proconfig FROM pg_proc WHERE oid = 'public.prevent_content_moderation_review_mutation()'::regprocedure");
        $this->assertFalse((bool) $function->prosecdef);
        $this->assertStringContainsString('search_path=pg_catalog, public', $function->proconfig);
        $triggers = DB::select("SELECT tgname FROM pg_trigger WHERE tgrelid = 'public.content_moderation_review_decisions'::regclass AND NOT tgisinternal ORDER BY tgname");
        $this->assertSame(['content_moderation_decisions_immutable_delete', 'content_moderation_decisions_immutable_update'], array_column($triggers, 'tgname'));
        foreach (['anon', 'authenticated'] as $role) {
            $this->assertFalse((bool) DB::selectOne("SELECT has_function_privilege(?, 'public.prevent_content_moderation_review_mutation()', 'EXECUTE') AS allowed", [$role])->allowed);
        }
    }

    public function test_moderation_decision_mutations_are_rejected_in_postgresql(): void
    {
        DB::beginTransaction();
        try {
            $event = DB::table('content_moderation_events')->insertGetId([
                'surface' => 'comment', 'action' => 'review', 'status' => 'rejected', 'is_private' => false,
                'rule_ids' => '[]', 'categories' => '["harassment"]', 'fields' => '["body"]',
                'catalog_revision' => 1, 'revision' => 2, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $decision = DB::table('content_moderation_review_decisions')->insertGetId([
                'event_id' => $event, 'decision' => 'reject', 'reason' => 'policy_violation', 'event_revision' => 2, 'created_at' => now(),
            ]);
            foreach (['update', 'delete'] as $operation) {
                try {
                    DB::transaction(function () use ($operation, $decision): void {
                        $query = DB::table('content_moderation_review_decisions')->where('id', $decision);
                        $operation === 'update' ? $query->update(['reason' => 'false_positive']) : $query->delete();
                    });
                    $this->fail('Immutable decision unexpectedly changed.');
                } catch (\Illuminate\Database\QueryException $exception) {
                    $this->assertStringContainsString('moderation review history is immutable', $exception->getMessage());
                }
            }
            $this->assertSame('policy_violation', DB::table('content_moderation_review_decisions')->where('id', $decision)->value('reason'));
            foreach (['rewrite', 'delete'] as $operation) {
                try {
                    DB::transaction(function () use ($operation, $event): void {
                        $query = DB::table('content_moderation_events')->where('id', $event);
                        $operation === 'rewrite' ? $query->update(['action' => 'allow']) : $query->delete();
                    });
                    $this->fail('Immutable event metadata unexpectedly changed.');
                } catch (\Illuminate\Database\QueryException $exception) {
                    $this->assertStringContainsString('moderation event metadata is immutable', $exception->getMessage());
                }
            }
        } finally { DB::rollBack(); }
    }
}
