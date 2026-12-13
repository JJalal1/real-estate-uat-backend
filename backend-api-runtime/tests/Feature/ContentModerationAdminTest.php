<?php

namespace Tests\Feature;

use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationRule;
use App\Models\ModerationViolation;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\ContentModeration\ContentModerationService;
use App\Services\ContentModeration\ContentModerationTargetService;
use App\Services\ContentModeration\EnforcementPolicy;
use App\Services\ContentModeration\ModerationCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ContentModerationAdminTest extends TestCase
{
    use RefreshDatabase;
    private const API = '/api/admin/content-moderation';

    protected function setUp(): void
    {
        parent::setUp(); Cache::flush();
        config(['content_moderation.enabled' => false, 'content_moderation.rules' => []]);
    }

    public function test_default_hard_kill_switch_bypasses_every_catalog_query_and_surface_starts_disabled(): void
    {
        $service = app(ContentModerationService::class);
        DB::enableQueryLog(); DB::flushQueryLog();
        $inspection = $service->inspect('comment', ['body' => 'يا غبي']);
        $this->assertSame('disabled', $inspection->decision->reason);
        $this->assertNull($service->record(null, $inspection));
        $this->assertSame([], DB::getQueryLog()); DB::disableQueryLog();
        $catalog = ContentModerationCatalog::query()->findOrFail(1);
        foreach ($catalog->surfaces as $enabled) $this->assertFalse($enabled);
        $this->assertFalse(config('web_session.enabled'));
    }

    public function test_package_i_catalog_installation_is_repeatable_and_public_only(): void
    {
        $catalog = app(ModerationCatalog::class);
        $snapshot = $catalog->snapshot();
        $publicRules = $catalog->rulesFor($snapshot, 'comment');
        $privateRules = $catalog->rulesFor($snapshot, 'private_message');
        $keys = array_column(require resource_path('content_moderation/package_i_public.php'), 'key');
        $this->assertSame($keys, array_values(array_intersect(array_column($publicRules, 'id'), $keys)));
        $this->assertSame([], array_intersect(array_column($privateRules, 'id'), $keys));

        $customized = ContentModerationRule::query()->where('key', $keys[0])->firstOrFail();
        $customized->forceFill(['enabled' => false])->save();
        $migration = require database_path('migrations/2026_12_13_010010_extend_public_content_moderation_catalog.php');
        $migration->up();

        $this->assertFalse($customized->fresh()->enabled);
        $this->assertSame($snapshot['revision'], ContentModerationCatalog::query()->findOrFail(1)->revision);
        $this->assertSame(count($keys), ContentModerationRule::query()->whereIn('key', $keys)->count());
    }

    public function test_existing_permissions_control_read_review_and_global_configuration_without_new_roles(): void
    {
        [, $normal] = $this->actor('normal');
        [, $reviewer] = $this->actor('reviewer', ['content.moderate']);
        [, $settings] = $this->actor('settings', ['settings.manage']);
        $this->getJson(self::API.'/workspace')->assertUnauthorized();
        $this->withHeaders($normal)->getJson(self::API.'/workspace')->assertForbidden();
        $this->withHeaders($settings)->getJson(self::API.'/workspace')->assertForbidden();
        $this->withHeaders($reviewer)->getJson(self::API.'/workspace')->assertOk()
            ->assertJsonPath('data.capabilities.can_manage', false)->assertJsonPath('data.capabilities.can_review', true)
            ->assertJsonPath('data.category_catalog_editable', false)->assertJsonCount(7, 'data.categories')
            ->assertJsonCount(6, 'data.surfaces')->assertJsonCount(42, 'data.policies');
        $this->postJson(self::API.'/rules', $this->rulePayload())->assertForbidden();
        $this->patchJson(self::API.'/surfaces/comment', ['expected_revision' => 2, 'enabled' => true])->assertForbidden();
        $this->assertSame(2, ContentModerationCatalog::query()->find(1)->revision);
    }

    public function test_suspended_accounts_cannot_use_admin_permissions(): void
    {
        [$owner, $headers] = $this->actor('suspended', owner: true);
        $owner->forceFill(['account_status' => User::STATUS_SUSPENDED])->saveQuietly();
        $this->withHeaders($headers)->getJson(self::API.'/workspace')->assertForbidden();
        $this->postJson(self::API.'/rules', $this->rulePayload())->assertForbidden();
    }

    public function test_penalty_simulation_ignores_unproven_reversed_expired_and_replayed_cases(): void
    {
        $path = self::API.'/penalty-simulation';
        [, $reviewer] = $this->actor('simulation-reviewer', ['content.moderate']);
        [, $manager] = $this->actor('simulation-manager', ['content.moderate', 'settings.manage']);
        $this->getJson($path)->assertUnauthorized();
        $this->withHeaders($reviewer)->getJson($path)->assertForbidden();
        $this->withHeaders($manager)->getJson($path)->assertOk()->assertJsonPath('data.enforcement_enabled', false);

        $cases = [
            ['reference' => 1, 'severity' => 'serious', 'state' => 'unproven', 'age_days' => 0],
            ['reference' => 2, 'severity' => 'moderate', 'state' => 'confirmed', 'age_days' => 59],
            ['reference' => 2, 'severity' => 'moderate', 'state' => 'confirmed', 'age_days' => 59],
            ['reference' => 3, 'severity' => 'minor', 'state' => 'confirmed', 'age_days' => 30],
            ['reference' => 4, 'severity' => 'serious', 'state' => 'confirmed', 'age_days' => 0],
            ['reference' => 4, 'severity' => 'serious', 'state' => 'reversed', 'age_days' => 0],
        ];
        $this->postJson($path, ['cases' => $cases])->assertOk()
            ->assertJsonPath('data.mode', 'simulation')->assertJsonPath('data.enforcement_enabled', false)
            ->assertJsonPath('data.total_points', 3)->assertJsonPath('data.result', 'notice')
            ->assertJsonPath('data.entries.0.result', 'unproven')->assertJsonPath('data.entries.2.result', 'duplicate')
            ->assertJsonPath('data.entries.3.result', 'expired')->assertJsonPath('data.entries.4.result', 'reversed');
        $this->postJson($path, ['cases' => $cases, 'user_id' => 123])->assertUnprocessable();
        $this->postJson($path, ['cases' => $cases, 'thresholds' => ['notice' => 3, 'capability_review' => 2, 'senior_review' => 9]])
            ->assertUnprocessable()->assertJsonValidationErrors('thresholds.capability_review');
        $this->postJson($path, ['cases' => $cases, 'thresholds' => ['notice' => 1, 'capability_review' => 3, 'senior_review' => 9],
            'capability_duration_days' => 2])->assertOk()->assertJsonPath('data.result', 'capability_review')->assertJsonPath('data.duration_days', 2);
        $this->assertDatabaseCount('support_moderation_actions', 0);
        $this->assertDatabaseCount('content_moderation_events', 0);
    }

    public function test_enforcement_policy_changes_are_versioned_audited_and_stopped_without_enabling_deployment(): void
    {
        $path = self::API.'/enforcement';
        config(['content_moderation.enforcement_enabled' => false]);
        [, $reviewer] = $this->actor('enforcement-review', ['content.moderate']);
        [, $settings] = $this->actor('enforcement-settings', ['settings.manage']);
        [$manager, $admin] = $this->actor('enforcement-admin', ['content.moderate', 'settings.manage']);
        $this->getJson($path)->assertUnauthorized();
        $this->withHeaders($reviewer)->getJson($path)->assertForbidden();
        $this->patchJson($path.'/emergency', ['expected_revision' => 1, 'stopped' => true, 'reason' => 'Unauthorized emergency'])->assertForbidden();
        $this->withHeaders($settings)->getJson($path.'/violations')->assertForbidden();

        $this->withHeaders($admin)->getJson($path)->assertOk()->assertJsonPath('data.policy.revision', 1)
            ->assertJsonPath('data.policy.rules', null)->assertJsonPath('data.armed', false);
        $rules = ['severities' => EnforcementPolicy::REFERENCE_SEVERITIES, 'actions' => EnforcementPolicy::REFERENCE_ACTIONS];
        $rules['actions']['warning']['enabled'] = true;
        $request = ['expected_revision' => 1, 'rules' => $rules, 'enabled' => true, 'reason' => 'Approved synthetic configuration'];
        $this->patchJson($path, $request)->assertOk()->assertJsonPath('data.policy.revision', 2)
            ->assertJsonPath('data.policy.enabled', true)->assertJsonPath('data.armed', false);
        $this->patchJson($path, $request)->assertConflict()->assertJsonPath('meta.current_revision', 2);

        config(['content_moderation.enforcement_enabled' => true]);
        $this->getJson($path)->assertOk()->assertJsonPath('data.armed', true);
        $this->patchJson($path.'/emergency', ['expected_revision' => 2, 'stopped' => true, 'reason' => 'Pause synthetic enforcement'])
            ->assertOk()->assertJsonPath('data.policy.revision', 3)->assertJsonPath('data.policy.rules_revision', 2)->assertJsonPath('data.armed', false);
        $this->getJson($path)->assertOk()->assertJsonCount(3, 'data.history.items')
            ->assertJsonPath('data.history.items.0.actor_user_id', $manager->id)
            ->assertJsonPath('data.history.items.1.emergency_stopped', false)
            ->assertJsonPath('data.history.items.1.rules.actions.warning.enabled', true);
        $this->patchJson($path.'/emergency', ['expected_revision' => 3, 'stopped' => false, 'reason' => 'Resume synthetic enforcement'])
            ->assertOk()->assertJsonPath('data.armed', true);
        $this->assertDatabaseHas('audit_logs', ['action' => 'content_moderation.enforcement.settings_updated', 'subject_id' => 2]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'content_moderation.enforcement.emergency_stopped', 'subject_id' => 3]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'content_moderation.enforcement.emergency_resumed', 'subject_id' => 4]);

        foreach (['update', 'delete'] as $operation) {
            try {
                DB::transaction(function () use ($operation): void {
                    $query = DB::table('moderation_enforcement_policies')->where('revision', 2);
                    $operation === 'update' ? $query->update(['enabled' => false]) : $query->delete();
                });
                $this->fail('Policy revisions must be immutable.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertStringContainsString('moderation enforcement policy history is immutable', $exception->getMessage());
            }
        }
    }

    public function test_enforcement_policy_rejects_permanent_actions_and_unbounded_temporary_durations(): void
    {
        $path = self::API.'/enforcement';
        [, $admin] = $this->actor('enforcement-validation', ['content.moderate', 'settings.manage']);
        $rules = ['severities' => EnforcementPolicy::REFERENCE_SEVERITIES, 'actions' => EnforcementPolicy::REFERENCE_ACTIONS];
        $input = ['expected_revision' => 1, 'rules' => $rules, 'enabled' => false, 'reason' => 'Adjust synthetic thresholds'];
        $input['rules']['actions']['permanent_ban'] = $rules['actions']['suspend_account'];
        $this->withHeaders($admin)->patchJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('rules.actions');
        $input['rules'] = $rules;
        $input['rules']['actions']['suspend_account']['duration_hours'] = 0;
        $this->patchJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('rules.actions.suspend_account.duration_hours');
        $input['rules'] = $rules;
        $input['rules']['actions']['suspend_account']['duration_hours'] = 8761;
        $this->patchJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('rules.actions.suspend_account.duration_hours');
        $this->assertDatabaseCount('moderation_enforcement_policies', 1);
    }

    public function test_enforcement_records_show_decisions_without_private_evidence_or_retry_identifiers(): void
    {
        $path = self::API.'/enforcement';
        [$manager, $admin] = $this->actor('enforcement-records', ['content.moderate', 'settings.manage']);
        [$account] = $this->actor('enforcement-subject');
        $violation = DB::table('moderation_violations')->insertGetId([
            'user_id' => $account->id, 'confirmed_by_user_id' => $manager->id, 'content_type' => 'private_message',
            'source_type' => 'support_report', 'source_id' => 7, 'content_id' => '6', 'fingerprint' => str_repeat('a', 64),
            'content_fingerprint' => str_repeat('b', 64), 'severity' => 'serious', 'confirmed_at' => now(),
            'points' => 3, 'expires_at' => now()->addDay(),
        ]);
        $action = \App\Models\SupportModerationAction::query()->create([
            'actor_user_id' => $manager->id, 'user_id' => $account->id, 'scope' => 'account',
            'reason' => 'Unexposed private evidence.', 'expires_at' => now()->addHour(),
        ]);
        $sanction = DB::table('moderation_enforcement_sanctions')->insertGetId([
            'user_id' => $account->id, 'violation_id' => $violation, 'support_moderation_action_id' => $action->id,
            'policy_revision' => 1, 'action' => 'suspend_account', 'threshold' => 3, 'basis_violation_ids' => json_encode([$violation], JSON_THROW_ON_ERROR),
            'started_at' => now(), 'expires_at' => now()->addHour(), 'basis_expires_at' => now()->addDay(),
        ]);
        $appeal = \App\Models\SupportCase::query()->create([
            'requester_user_id' => $account->id, 'reference' => 'SYNTH-APPEAL', 'kind' => 'support_ticket', 'subject' => 'Synthetic appeal',
            'description' => 'Unexposed private evidence.', 'reason_code' => 'moderation_appeal', 'target_type' => 'moderation_appeal',
            'target_id' => $action->id, 'status' => 'resolved', 'sla_due_at' => now()->addDay(),
        ]);
        $appeal->events()->create([
            'event' => 'moderation_appeal_decided', 'actor_user_id' => $manager->id,
            'metadata' => ['decision' => 'uphold', 'client_key' => 'unexposed-retry', 'reason' => 'Unexposed private evidence.'], 'created_at' => now(),
        ]);

        $this->withHeaders($admin)->getJson($path.'/violations?user_id='.$account->id)->assertOk()
            ->assertJsonPath('data.items.0.id', $violation)->assertJsonPath('data.items.0.points', 3)
            ->assertJsonPath('data.behavior.confirmed_by_type.private_message', 1)->assertJsonPath('data.behavior.repeated_confirmed', false)
            ->assertJsonMissingPath('data.items.0.fingerprint')->assertJsonMissingPath('data.items.0.content_fingerprint')
            ->assertJsonMissingPath('data.items.0.source_id')->assertJsonMissingPath('data.items.0.content_id');
        $this->getJson($path.'/sanctions')->assertOk()->assertJsonPath('data.items.0.id', $sanction)
            ->assertJsonPath('data.items.0.state', 'active')->assertDontSee('Unexposed private evidence.');
        $this->getJson($path.'/appeals')->assertOk()->assertJsonPath('data.items.0.reference', 'SYNTH-APPEAL')
            ->assertJsonPath('data.items.0.outcome', 'uphold')->assertDontSee('Unexposed private evidence.')->assertDontSee('unexposed-retry');
    }

    public function test_rule_crud_uses_global_revision_and_archive_preserves_history_without_pattern_in_audit(): void
    {
        [, $headers] = $this->actor('owner-crud', owner: true);
        $created = $this->withHeaders($headers)->postJson(self::API.'/rules', $this->rulePayload())
            ->assertCreated()->assertJsonPath('data.revision', 3)->assertJsonPath('data.rule.pattern', 'synthetic-dictionary-marker');
        $id = $created->json('data.rule.id');
        $this->getJson(self::API.'/rules/'.$id)->assertOk()->assertJsonPath('data.revision', 3)->assertJsonPath('data.rule.id', $id);
        $this->patchJson(self::API.'/rules/'.$id, ['expected_revision' => 2, 'pattern' => 'lost update'])
            ->assertConflict()->assertJsonPath('code', 'moderation_revision_conflict')->assertJsonPath('meta.current_revision', 3);
        $this->assertDatabaseHas('content_moderation_rules', ['id' => $id, 'pattern' => 'synthetic-dictionary-marker']);
        $this->patchJson(self::API.'/rules/'.$id, ['expected_revision' => 3, 'pattern' => 'replacement-marker'])
            ->assertOk()->assertJsonPath('data.revision', 4);
        $this->deleteJson(self::API.'/rules/'.$id, ['expected_revision' => 4])->assertOk()->assertJsonPath('data.revision', 5)
            ->assertJsonPath('data.rule.enabled', false);
        $this->assertNotNull(ContentModerationRule::query()->find($id)->archived_at);
        $this->getJson(self::API.'/rules?archived=1')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->patchJson(self::API.'/rules/'.$id, ['expected_revision' => 5, 'enabled' => true])->assertConflict();
        $audit = DB::table('audit_logs')->where('action', 'like', 'content_moderation.%')->pluck('metadata')->implode(' ');
        $this->assertStringNotContainsString('marker', $audit);
        $this->assertDatabaseHas('audit_logs', ['action' => 'content_moderation.rule.archived']);
    }

    public function test_unsafe_regex_and_excessive_byte_length_roll_back_dictionary_and_revision(): void
    {
        [, $headers] = $this->actor('owner-validation', owner: true);
        $count = ContentModerationRule::query()->count();
        foreach (['(?R)', '(a\\g<1>?b)', 'a*', '[', str_repeat('ع', 129)] as $pattern) {
            $this->withHeaders($headers)->postJson(self::API.'/rules', array_replace($this->rulePayload(), ['kind' => 'regex', 'pattern' => $pattern]))
                ->assertUnprocessable()->assertJsonValidationErrors('pattern');
        }
        $this->assertDatabaseCount('content_moderation_rules', $count);
        $this->assertSame(2, ContentModerationCatalog::query()->find(1)->revision);
        $this->patchJson(self::API.'/policies', ['expected_revision' => 2, 'policies' => [
            ['category' => 'insults', 'surface' => 'comment', 'action' => 'block'],
            ['category' => 'insults', 'surface' => 'comment', 'action' => 'allow'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('policies');
    }

    public function test_rule_language_surface_exception_and_policy_changes_reach_an_existing_service_instance(): void
    {
        [, $headers] = $this->actor('owner-cache', owner: true);
        config(['content_moderation.enabled' => true]); $service = app(ContentModerationService::class);
        $this->assertSame('surface_disabled', $service->inspect('comment', ['body' => 'يا غبي'])->decision->reason);
        $this->withHeaders($headers)->patchJson(self::API.'/surfaces/comment', ['expected_revision' => 2, 'enabled' => true])->assertOk();
        $this->assertSame('hide', $service->inspect('comment', ['body' => 'يا غبي'])->decision->action);
        $this->patchJson(self::API.'/policies', ['expected_revision' => 3, 'policies' => [['category' => 'insults', 'surface' => 'comment', 'action' => 'block']]])
            ->assertOk()->assertJsonPath('data.revision', 4);
        $this->assertSame('block', $service->inspect('comment', ['body' => 'يا غبي'])->decision->action);
        $this->postJson(self::API.'/rules', array_replace($this->rulePayload(), ['expected_revision' => 4, 'kind' => 'exception', 'pattern' => 'يا غبي اختبار مسموح', 'language' => 'ar', 'surfaces' => ['comment']]))
            ->assertCreated()->assertJsonPath('data.revision', 5);
        $this->assertSame('allow', $service->inspect('comment', ['body' => 'يا غبي اختبار مسموح'])->decision->action);
        $this->assertSame('block', $service->inspect('comment', ['body' => 'يا غبي اختبار مسموح ثم يا غبي'])->decision->action);
    }

    public function test_warm_inspection_uses_one_revision_query_and_never_a_query_per_word(): void
    {
        $this->enable('comment'); $service = app(ContentModerationService::class);
        $service->inspect('comment', ['body' => 'شقة جميلة في عدن']);
        DB::enableQueryLog(); DB::flushQueryLog();
        $service->inspect('comment', ['body' => str_repeat('شقة جميلة في عدن ', 300)]);
        $queries = DB::getQueryLog(); DB::disableQueryLog();
        $this->assertCount(1, $queries);
        $this->assertStringContainsString('content_moderation_catalogs', $queries[0]['query']);
        $this->assertStringNotContainsString('content_moderation_rules', $queries[0]['query']);
    }

    public function test_file_cache_round_trip_uses_only_arrays_and_fresh_services_see_revision_changes(): void
    {
        $path = sys_get_temp_dir().'/aqer-moderation-cache-'.bin2hex(random_bytes(8));
        mkdir($path, 0700);
        $this->enable('comment');
        $this->assertFalse(config('cache.serializable_classes'));
        config(['cache.default' => 'file', 'cache.stores.file.path' => $path, 'cache.stores.file.lock_path' => $path]);
        Cache::purge('file');
        try {
            $first = new ContentModerationService(new ModerationCatalog());
            $this->assertSame('hide', $first->inspect('comment', ['body' => 'يا غبي'])->decision->action);
            $second = new ContentModerationService(new ModerationCatalog());
            $this->assertSame('hide', $second->inspect('comment', ['body' => 'يا غبي'])->decision->action);
            $catalog = ContentModerationCatalog::query()->findOrFail(1);
            $policies = $catalog->policies; $policies['comment']['insults'] = 'block';
            $catalog->forceFill(['policies' => $policies, 'revision' => $catalog->revision + 1])->save();
            // Do not manually invalidate: independent processes must notice the
            // shared revision even while the previous file snapshot is present.
            $this->assertSame('block', $first->inspect('comment', ['body' => 'يا غبي'])->decision->action);
            $third = new ContentModerationService(new ModerationCatalog());
            $this->assertSame('block', $third->inspect('comment', ['body' => 'يا غبي'])->decision->action);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) $this->assertDoesNotMatchRegularExpression('/O:[0-9]+:"/', file_get_contents($file->getPathname()));
        } finally {
            Cache::purge('file'); config(['cache.default' => 'array']);
            \Illuminate\Support\Facades\File::deleteDirectory($path);
        }
    }

    public function test_masking_preserves_unrelated_unicode_and_never_changes_password_token_or_nested_fields(): void
    {
        $this->enable('comment'); $service = app(ContentModerationService::class);
        $input = ['body' => '🌴 إعلان؛ يا قَــذِر! 🏠', 'password' => 'يا غبي', 'token' => 'سأقتلك', 'metadata' => ['body' => 'سأقتلك']];
        $inspection = $service->inspect('comment', $input);
        $this->assertSame('hide', $inspection->decision->action);
        $masked = $inspection->sanitizedFields()['body'];
        $this->assertMatchesRegularExpression('/^🌴 إعلان؛ \*+! 🏠$/u', $masked);
        $this->assertSame(['body'], array_keys($inspection->pendingFields()));
        $this->assertSame('يا غبي', $input['password']);
        $this->assertSame(['body'], $inspection->toArray()['masked_fields']);
        $this->assertStringNotContainsString('قَ', json_encode($inspection->toArray()));
    }

    public function test_private_detection_is_content_free_and_not_readable_by_any_admin_even_via_direct_id(): void
    {
        [$sender] = $this->actor('private-sender'); [, $admin] = $this->actor('private-admin', owner: true);
        $this->enable('private_message'); $service = app(ContentModerationService::class);
        Http::preventStrayRequests(); Log::spy();
        $inspection = $service->inspect('private_message', ['body' => 'private-unique-marker بافضح صورك', 'token' => 'technical-unique-marker']);
        $event = $service->record($sender, $inspection, ['subject_type' => 'property', 'subject_id' => 987, 'pending_fields' => ['body' => 'injection-marker']]);
        $this->assertSame('private_held', $event->status);
        foreach (['actor_user_id', 'subject_id', 'subject_type', 'input_hash', 'pending_fields', 'expected_subject_hash'] as $key) $this->assertNull($event->$key, $key);
        $raw = json_encode(DB::table('content_moderation_events')->find($event->id), JSON_UNESCAPED_UNICODE);
        foreach (['unique-marker', 'injection-marker', 'بافضح'] as $text) $this->assertStringNotContainsString($text, $raw);
        $this->withHeaders($admin)->getJson(self::API.'/events')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::API.'/events/'.$event->id)->assertNotFound();
        $this->postJson(self::API.'/events/'.$event->id.'/decision', ['expected_revision' => 1, 'decision' => 'approve', 'reason' => 'false_positive'])->assertNotFound();
        $stats = $this->getJson(self::API.'/statistics')->assertOk()->assertJsonPath('data.private.total', 1)->assertJsonPath('data.total', 1);
        $this->assertStringNotContainsString('unique-marker', $stats->getContent());
        foreach (['debug', 'info', 'warning', 'error', 'critical', 'log'] as $method) Log::shouldNotHaveReceived($method);
        Http::assertNothingSent();
    }

    public function test_public_review_encrypts_pending_fields_and_list_and_audit_never_contain_them(): void
    {
        [$sender] = $this->actor('public-sender'); [, $admin] = $this->actor('public-admin', owner: true);
        $event = $this->pending($sender);
        $stored = DB::table('content_moderation_events')->where('id', $event->id)->value('pending_fields');
        $this->assertNotEmpty($stored); $this->assertStringNotContainsString('public-unique-marker', $stored);
        $list = $this->withHeaders($admin)->getJson(self::API.'/events?status=pending')->assertOk()->assertJsonPath('data.0.id', $event->id)
            ->assertJsonMissingPath('data.0.pending_fields')->assertJsonMissingPath('data.0.actor_user_id');
        $this->assertStringNotContainsString('public-unique-marker', $list->getContent());
        $detail = $this->getJson(self::API.'/events/'.$event->id)->assertOk()->assertJsonPath('data.pending_fields.body', 'public-unique-marker بافضح صورك')
            ->assertJsonMissingPath('data.pending_fields.password')->assertJsonPath('data.can_review', true);
        $this->assertStringContainsString('no-store', $detail->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public-unique-marker', DB::table('audit_logs')->pluck('metadata')->implode(' '));
    }

    public function test_approval_only_permits_resubmission_and_apply_clears_payload_preserving_human_decision(): void
    {
        [$sender] = $this->actor('review-sender'); [, $admin] = $this->actor('review-admin', owner: true);
        $event = $this->pending($sender); $before = $sender->fresh()->toArray();
        $this->withHeaders($admin)->postJson(self::API.'/events/'.$event->id.'/decision', [
            'expected_revision' => 1, 'decision' => 'approve', 'reason' => 'context_allowed',
        ])->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.revision', 2)
            ->assertJsonPath('data.human_decision', 'approve');
        $this->assertSame($before, $sender->fresh()->toArray());
        $this->assertDatabaseCount('listing_comments', 0);
        $approved = $event->fresh(); $hash = $approved->input_hash;
        $this->assertSame('public-unique-marker بافضح صورك', $approved->pending_fields['body']);
        app(ContentModerationService::class)->markApplied($approved, ['subject_type' => 'comment', 'subject_id' => 9]);
        $this->assertNull($approved->fresh()->pending_fields); $this->assertSame($hash, $approved->fresh()->input_hash);
        $this->assertSame('approve', $approved->fresh()->human_decision); $this->assertSame('applied', $approved->fresh()->status);
        $this->getJson(self::API.'/events/'.$event->id)->assertOk()->assertJsonPath('data.pending_fields', [])
            ->assertJsonPath('data.decisions.0.reason', 'context_allowed');
        $this->assertStringNotContainsString('public-unique-marker', DB::table('content_moderation_review_decisions')->get()->toJson());
    }

    public function test_self_approval_revision_conflict_and_changed_catalog_cannot_bypass_review(): void
    {
        [$owner, $ownerHeaders] = $this->actor('self', owner: true);
        [, $otherHeaders] = $this->actor('other-reviewer', ['content.moderate', 'settings.manage']);
        $event = $this->pending($owner);
        $decision = ['expected_revision' => 1, 'decision' => 'approve', 'reason' => 'false_positive'];
        $this->withHeaders($ownerHeaders)->postJson(self::API.'/events/'.$event->id.'/decision', $decision)->assertForbidden();
        $this->withHeaders($otherHeaders)->postJson(self::API.'/events/'.$event->id.'/decision', array_replace($decision, ['expected_revision' => 9]))
            ->assertConflict()->assertJsonPath('code', 'moderation_event_revision_conflict');
        $event = $this->pending($owner);
        ContentModerationCatalog::query()->whereKey(1)->increment('revision');
        $this->postJson(self::API.'/events/'.$event->id.'/decision', $decision)->assertConflict()->assertJsonPath('code', 'moderation_catalog_changed');
        $this->postJson(self::API.'/events/'.$event->id.'/decision', ['expected_revision' => 1, 'decision' => 'reject', 'reason' => 'insufficient_context'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertNull($event->fresh()->pending_fields);
    }

    public function test_changed_target_requires_new_review_and_wrong_reason_is_rejected(): void
    {
        [$sender] = $this->actor('changed-target'); [, $admin] = $this->actor('changed-target-admin', owner: true);
        $event = $this->pending($sender, ['subject_type' => 'user', 'subject_id' => $sender->id,
            'expected_subject_hash' => app(ContentModerationTargetService::class)->fingerprint($sender)]);
        $sender->forceFill(['name' => 'Different synthetic name'])->saveQuietly();
        $this->withHeaders($admin)->postJson(self::API.'/events/'.$event->id.'/decision', ['expected_revision' => 1, 'decision' => 'approve', 'reason' => 'false_positive'])
            ->assertConflict();
        $this->postJson(self::API.'/events/'.$event->id.'/decision', ['expected_revision' => 1, 'decision' => 'approve', 'reason' => 'policy_violation'])
            ->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame('pending', $event->fresh()->status);
        $this->assertDatabaseCount('content_moderation_review_decisions', 0);
    }

    public function test_personal_data_is_contextual_and_public_only_contact_prices_and_private_identity_are_allowed(): void
    {
        foreach (['listing', 'private_message'] as $surface) $this->enable($surface);
        $service = app(ContentModerationService::class);
        $this->assertSame('review', $service->inspect('listing', ['description' => 'رقم الهوية: ١٢٣٤٥٦٧٨'])->decision->action);
        $this->assertSame('allow', $service->inspect('listing', ['description' => 'اتصل ٧٧١٢٣٤٥٦٧ والإيجار ١٢٠٠٠٠'])->decision->action);
        $this->assertSame('allow', $service->inspect('private_message', ['body' => 'national id: 12345678'])->decision->action);
    }

    public function test_statistics_have_bounded_dates_and_only_metadata_aggregates(): void
    {
        [$actor] = $this->actor('stats-user'); [, $admin] = $this->actor('stats-admin', owner: true);
        $this->enable('comment'); $service = app(ContentModerationService::class);
        foreach (['شقة ممتازة', 'يا غبي', 'سأقتلك', 'بافضح صورك'] as $text) $service->record($actor, $service->inspect('comment', ['body' => $text]));
        $this->withHeaders($admin)->getJson(self::API.'/statistics')->assertOk()->assertJsonPath('data.total', 4)
            ->assertJsonCount(4, 'data.by_action')->assertJsonPath('data.review.pending', 1)->assertJsonPath('data.private.total', 0);
        $this->getJson(self::API.'/statistics?since=2024-01-01&until=2026-01-01')->assertUnprocessable();
        $this->getJson(self::API.'/statistics?since=2026-12-20&until=2026-12-10')->assertUnprocessable();
    }

    public function test_unpublished_identity_data_is_not_returned_in_staff_preview(): void
    {
        [$sender] = $this->actor('sensitive-public'); [, $admin] = $this->actor('sensitive-admin', owner: true);
        $this->enable('comment'); $service = app(ContentModerationService::class);
        $event = $service->record($sender, $service->inspect('comment', ['body' => 'national id: 12345678']));
        $response = $this->withHeaders($admin)->getJson(self::API.'/events/'.$event->id)->assertOk()
            ->assertJsonPath('data.preview_redacted', true)->assertJsonPath('data.pending_fields', []);
        $this->assertStringNotContainsString('12345678', $response->getContent());
        $this->assertSame('national id: 12345678', $event->pending_fields['body']);
    }

    public function test_decision_history_cannot_be_updated_or_deleted_directly(): void
    {
        [$sender] = $this->actor('immutable-user'); [, $admin] = $this->actor('immutable-admin', owner: true);
        $event = $this->pending($sender);
        $this->withHeaders($admin)->postJson(self::API.'/events/'.$event->id.'/decision', [
            'expected_revision' => 1, 'decision' => 'reject', 'reason' => 'policy_violation',
        ])->assertOk();
        foreach (['update', 'delete'] as $operation) {
            try {
                DB::transaction(function () use ($event, $operation): void {
                    $query = DB::table('content_moderation_review_decisions')->where('event_id', $event->id);
                    $operation === 'update' ? $query->update(['reason' => 'false_positive']) : $query->delete();
                });
                $this->fail('Decision audit must be immutable.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertStringContainsString('moderation review history is immutable', $exception->getMessage());
            }
        }
        $this->assertDatabaseHas('content_moderation_review_decisions', ['event_id' => $event->id, 'reason' => 'policy_violation']);
    }

    public function test_ledger_counts_only_confirmed_evidence_once_across_submission_and_review_retries(): void
    {
        [$sender] = $this->actor('confirmed-author');
        [$reviewer, $staff] = $this->actor('confirmed-reviewer', ['content.moderate']);
        config(['ugc_policy.enabled' => true, 'ugc_policy.version' => 'synthetic-review-policy']);
        $review = fn (ContentModerationEvent $event, string $reason, string $severity = 'minor') => $this->postJson(
            self::API."/events/{$event->id}/decision",
            ['expected_revision' => 1, 'decision' => 'reject', 'reason' => $reason, 'severity' => $severity],
            $staff,
        );

        $review($this->pending($sender), 'insufficient_context')->assertOk();
        $review($this->pending($sender), 'policy_violation')->assertOk();
        $service = app(ContentModerationService::class);
        $redacted = $service->record($sender, $service->inspect('comment', ['body' => 'national id: 12345678']));
        $this->getJson(self::API."/events/{$redacted->id}", $staff)->assertOk()->assertJsonPath('data.preview_redacted', true);
        $review($redacted, 'policy_violation')->assertOk();
        $this->assertDatabaseCount('moderation_violations', 0);
        $event = $this->pending($sender);
        $this->getJson(self::API."/events/{$event->id}", $staff)->assertOk()->assertJsonPath('data.preview_redacted', false);
        $review($event, 'policy_violation', 'serious')->assertOk();
        $review($event, 'policy_violation')->assertConflict();
        $duplicate = $this->pending($sender);
        $this->getJson(self::API."/events/{$duplicate->id}", $staff)->assertOk();
        $review($duplicate, 'policy_violation')->assertOk();

        $record = ModerationViolation::query()->sole();
        $this->assertEquals($sender->id, $record->user_id);
        $this->assertEquals($reviewer->id, $record->confirmed_by_user_id);
        $this->assertEquals($event->id, $record->source_event_id);
        $this->assertSame('serious', $record->severity);
        $this->assertSame('synthetic-review-policy', $record->policy_version);
        $this->assertFalse($record->published_evidence);
        $this->assertSame(0, $record->points);
        $this->assertNull($record->expires_at);
        $this->assertStringNotContainsString('public-unique-marker', $record->toJson());
        try {
            DB::transaction(fn () => DB::table('moderation_violations')->where('id', $record->id)->update(['points' => 99]));
            $this->fail('The adjudicated score must not change after recording.');
        } catch (\Illuminate\Database\QueryException $exception) {
            $this->assertStringContainsString('moderation violation facts are immutable', $exception->getMessage());
        }
    }

    public function test_removing_reviewer_does_not_erase_or_rewrite_immutable_decision_history(): void
    {
        [$sender] = $this->actor('reviewer-removal-author');
        [$reviewer, $headers] = $this->actor('reviewer-removal-staff', ['content.moderate']);
        $event = $this->pending($sender);
        $this->withHeaders($headers)->postJson(self::API.'/events/'.$event->id.'/decision', [
            'expected_revision' => 1, 'decision' => 'reject', 'reason' => 'insufficient_context',
        ])->assertOk();
        $snapshot = DB::table('content_moderation_review_decisions')->where('event_id', $event->id)->first();
        $reviewer->delete();
        $this->assertEquals($snapshot, DB::table('content_moderation_review_decisions')->where('event_id', $event->id)->first());
        $this->assertDatabaseMissing('users', ['id' => $reviewer->id]);
    }

    public function test_engine_event_metadata_cannot_be_rewritten_or_deleted_while_review_state_can_change(): void
    {
        [$sender] = $this->actor('immutable-event');
        $event = $this->pending($sender);
        foreach (['rewrite', 'delete'] as $operation) {
            try {
                DB::transaction(function () use ($event, $operation): void {
                    $query = DB::table('content_moderation_events')->where('id', $event->id);
                    $operation === 'rewrite' ? $query->update(['action' => 'allow']) : $query->delete();
                });
                $this->fail('Event metadata must remain unchanged.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertStringContainsString('moderation event metadata is immutable', $exception->getMessage());
            }
        }
        $this->assertSame('review', $event->fresh()->action);
        $sender->delete(); // Nullable actor reference must not erase its content-free history.
        $this->assertNull($event->fresh()->actor_user_id);
        $this->assertSame('review', $event->fresh()->action);
    }

    private function enable(string $surface): void
    {
        config(['content_moderation.enabled' => true]);
        $catalog = ContentModerationCatalog::query()->findOrFail(1); $surfaces = $catalog->surfaces; $surfaces[$surface] = true;
        $catalog->forceFill(['surfaces' => $surfaces, 'revision' => $catalog->revision + 1])->save();
        app(ModerationCatalog::class)->invalidate();
    }

    private function pending(User $sender, array $context = []): ContentModerationEvent
    {
        $this->enable('comment'); $service = app(ContentModerationService::class);
        return $service->record($sender, $service->inspect('comment', ['body' => 'public-unique-marker بافضح صورك', 'password' => 'never-collect-secret']),
            $context + ['subject_type' => 'comment', 'status' => 'pending']);
    }

    public function test_rule_creation_accepts_explicit_empty_surfaces_for_all_content_types(): void
    {
        [, $headers] = $this->actor('all-content-rule-admin', ['content.moderate', 'settings.manage']);
        $payload = $this->rulePayload();
        unset($payload['surfaces']);
        $this->withHeaders($headers)->postJson('/api/admin/content-moderation/rules', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('surfaces');
        $this->postJson('/api/admin/content-moderation/rules', $payload + ['surfaces' => []])
            ->assertCreated()->assertJsonPath('data.revision', 3)->assertJsonPath('data.rule.surfaces', []);
    }

    private function rulePayload(): array
    {
        return ['expected_revision' => 2, 'kind' => 'literal', 'category' => 'insults', 'pattern' => 'synthetic-dictionary-marker',
            'language' => 'en', 'surfaces' => ['comment'], 'enabled' => true, 'evasion' => false];
    }

    private function actor(string $key, array $permissions = [], bool $owner = false): array
    {
        $user = User::query()->create(['name' => 'Synthetic '.$key, 'email' => $key.'@moderation.test',
            'phone' => '+9677'.substr(hash('crc32b', $key), 0, 8), 'phone_verified_at' => now(),
            'profile_completed_at' => now(), 'account_status' => 'active', 'password' => Hash::make('synthetic-password')]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->value('id'));
        if ($owner) $user->forceFill(['is_platform_owner' => true])->saveQuietly();
        foreach ($permissions as $permission) $user->permissionOverrides()->create(['permission_id' => Permission::query()->where('key', $permission)->value('id'), 'effect' => 'allow']);
        $token = 'moderation-'.hash('sha256', $key);
        $user->apiTokens()->create(['name' => 'synthetic-local', 'token_hash' => hash('sha256', $token), 'token_prefix' => substr($token, 0, 12), 'expires_at' => now()->addYear()]);
        return [$user, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']];
    }
}
