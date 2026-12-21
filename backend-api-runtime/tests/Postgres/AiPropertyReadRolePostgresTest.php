<?php

namespace Tests\Postgres;

use App\Models\CloudTaskEvent;
use App\Models\Property;
use App\Services\CloudAssetStorageService;
use App\Services\DohaPropertyReadContract;
use App\Services\GeminiClient;
use App\Services\ListingVideoWorker;
use App\Services\PropertySemanticIndex;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\IsolatedAiPostgresTestCase;

class AiPropertyReadRolePostgresTest extends IsolatedAiPostgresTestCase
{
    private int $owner;
    private int $consent;

    protected function setUp(): void
    {
        parent::setUp();
        $document = [
            'key' => 'ai', 'version' => 'role-fixture', 'locale' => 'ar',
            'effective_at' => '2026-01-01T00:00:00+03:00', 'approval_reference' => 'synthetic-role',
            'text' => 'إفصاح اصطناعي لاختبار الصلاحيات', 'sha256' => hash('sha256', 'إفصاح اصطناعي لاختبار الصلاحيات'),
        ];
        config(['ai_semantic.enabled' => true, 'ai_semantic.driver' => 'portable',
            'gemini.enabled' => true, 'gemini.key' => 'synthetic-http-fake-only',
            'gemini.measure_usage' => false, 'ai_access.private_enabled' => true, 'ai_access.regions' => 'YE',
            'ai_access.eligibility_approval' => 'synthetic-role', 'cloud_events.worker_only' => true,
            'legal_documents.origin' => 'https://example.test', 'legal_documents.catalog' => [$document]]);
        $this->owner = $this->insert('users', [
            'name' => 'حساب اختبار الصلاحيات', 'email' => $this->prefix.'@example.test', 'password' => 'synthetic-unusable',
            'account_status' => 'active', 'identity_policy_version' => 2, 'profile_completed_at' => now(),
            'phone_verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->admin->table('public.ai_review_eligibilities')->insert([
            'user_id' => $this->owner, 'region_code' => 'YE', 'approval_reference' => 'synthetic-role',
            'adult_verified_at' => now()->subDay(), 'expires_at' => now()->addDay(),
        ]);
        $this->consent = $this->insert('ai_transfer_decisions', [
            'user_id' => $this->owner, 'purpose' => 'listing_index', 'decision' => 'accepted',
            'version' => $document['version'], 'document_sha256' => $document['sha256'], 'decided_at' => now(),
        ]);
        $users = ['id','account_status','phone_verified_at','identity_policy_version','profile_completed_at','support_publication_hold_case_id'];
        foreach (['worker', 'video'] as $scope) {
            $this->grantRead($scope, 'properties', $scope === 'worker' ? DohaPropertyReadContract::WORKER : DohaPropertyReadContract::VIDEO);
            $this->grantRead($scope, 'users', $scope === 'video' ? [...$users, 'email_verified_at'] : $users);
            $this->grantRead($scope, 'support_moderation_actions',
                ['id','user_id','scope', $scope === 'worker' ? 'property_id' : 'listing_video_id',
                    'restriction_kind','lifted_at','expires_at']);
        }
        $this->grantRead('worker', 'ai_review_eligibilities',
            ['user_id','region_code','approval_reference','adult_verified_at','expires_at']);
        $this->grantRead('worker', 'ai_transfer_decisions',
            ['id','user_id','purpose','decision','version','document_sha256','decided_at']);
        $worker = $this->roles['worker'];
        $this->grantMetrics('worker');
        $this->admin->unprepared("GRANT UPDATE (id) ON public.properties TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_lock ON public.properties FOR UPDATE TO $worker USING (true) WITH CHECK (false)");
        $this->admin->unprepared("GRANT SELECT, DELETE, UPDATE (embedding,updated_at) ON public.property_search_embeddings TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_embedding ON public.property_search_embeddings TO $worker USING (true) WITH CHECK (true)");
        $this->admin->unprepared("GRANT SELECT ON public.cloud_task_events TO $worker");
        $this->admin->unprepared("GRANT UPDATE (state,last_failure,lease_until,run_token,finished_at,updated_at) ON public.cloud_task_events TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_events ON public.cloud_task_events TO $worker USING (kind LIKE 'semantic.%') WITH CHECK (kind LIKE 'semantic.%')");
        $this->admin->unprepared("GRANT INSERT ON public.property_search_embeddings, public.cloud_task_events TO $worker");
        $video = $this->roles['video'];
        $this->admin->unprepared("GRANT SELECT ON public.listing_videos TO $video");
        $this->admin->unprepared("GRANT UPDATE (state,attempt,work_token,work_until,renditions,duration_ms,session_uri,cleaned_at,updated_at)
            ON public.listing_videos TO $video");
        $this->admin->unprepared("CREATE POLICY {$video}_videos ON public.listing_videos TO $video USING (true) WITH CHECK (true)");
    }

    public function test_worker_refreshes_with_the_unexpired_draft_scope_and_stores_one_fake_vector(): void
    {
        $before = $this->admin->table('public.ai_feature_usage')->count();
        $property = $this->property();
        $event = $this->embedding($property);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'embedding' => ['values' => array_fill(0, 768, 1)],
        ])]);
        $this->asRole('worker', function () use ($event) {
            $this->assertTrue(app(DohaPropertyReadContract::class)->satisfied('worker'));
            app(PropertySemanticIndex::class)->refresh($event);
            app(PropertySemanticIndex::class)->refresh($event);
        });
        Http::assertSentCount(1);
        $vector = $this->admin->table('public.property_search_embeddings')->where('property_id', $property)->value('embedding');
        $this->assertCount(768, json_decode($vector, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($before, $this->admin->table('public.ai_feature_usage')->count());
    }

    public function test_worker_rejects_a_legacy_expired_property_before_transferring_its_text(): void
    {
        $property = $this->property(['draft_expires_at' => now()->subMinute()]);
        $event = $this->embedding($property);
        Http::fake();
        $this->asRole('worker', fn () => app(PropertySemanticIndex::class)->refresh($event));
        Http::assertNothingSent();
        $this->assertFalse($this->admin->table('public.property_search_embeddings')->where('property_id', $property)->exists());
    }

    public function test_read_only_projection_reconciles_indexes_once_and_forgets_revoked_consent(): void
    {
        $property = $this->property();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'embedding' => ['values' => array_fill(0, 768, 1)],
        ])]);
        $this->asRole('worker', function ($connection) use ($property): void {
            $this->assertFalse((bool) $connection->scalar("SELECT has_any_column_privilege(current_user,'properties','UPDATE')"));
            $this->denied(fn () => $connection->table('properties')->where('id', $property)->lockForUpdate()->first(['id']));
            $index = app(PropertySemanticIndex::class);
            $event = (new CloudTaskEvent)->forceFill(['payload' => ['property_id' => $property]]);
            $index->reconcileVisibility($event);
            $index->reconcileVisibility($event);
            $refresh = CloudTaskEvent::query()->where('kind', PropertySemanticIndex::REFRESH)->sole();
            $index->refresh($refresh);
            $index->refresh($refresh);
            $this->assertSame(1, $connection->table('property_search_embeddings')->where('property_id', $property)->count());
            $this->denied(fn () => $connection->table('public.properties')->where('id', $property)->update(['id' => $property]));
        });
        Http::assertSentCount(1);
        $this->admin->table('public.ai_transfer_decisions')->where('id', $this->consent)->update(['decision' => 'rejected']);
        $this->asRole('worker', function () use ($property): void {
            $this->assertFalse(app(PropertySemanticIndex::class)->queue($property));
            $this->assertFalse(DB::table('property_search_embeddings')->where('property_id', $property)->exists());
        });
        Http::assertSentCount(1);
    }

    public function test_video_claim_reaches_storage_through_its_real_restricted_property_read(): void
    {
        $this->admin->table('public.users')->where('id', $this->owner)
            ->update(['phone_verified_at'=>null,'email_verified_at'=>now()]);
        $property = $this->property(['status' => 'draft', 'review_status' => 'draft', 'draft_expires_at' => now()->addDay()]);
        [$id, $event] = $this->video($property);
        $this->mock(CloudAssetStorageService::class)->shouldReceive('downloadListingIntake')->once()
            ->andThrow(new RuntimeException('synthetic_stop_before_storage'));
        $this->asRole('video', function () use ($event) {
            $this->assertTrue(app(DohaPropertyReadContract::class)->satisfied('video'));
            try {
                app(ListingVideoWorker::class)->process($event);
            } catch (RuntimeException $error) {
                $this->assertSame('video_processing_failed', $error->getMessage());
                return;
            }
            $this->fail('The synthetic storage failure must be surfaced by the real video worker.');
        });
        $this->assertSame('received', $this->admin->table('public.listing_videos')->where('id', $id)->value('state'));
    }

    public function test_expired_draft_cannot_be_claimed_by_the_video_worker(): void
    {
        $property = $this->property(['status' => 'draft', 'review_status' => 'draft', 'draft_expires_at' => now()->subMinute()]);
        [$id, $event] = $this->video($property);
        $this->mock(CloudAssetStorageService::class)->shouldNotReceive('downloadListingIntake');
        $this->asRole('video', fn () => app(ListingVideoWorker::class)->process($event));
        $this->assertSame('failed', $this->admin->table('public.listing_videos')->where('id', $id)->value('state'));
    }

    public function test_projection_checker_rejects_the_original_missing_column_and_an_unsafe_view(): void
    {
        foreach (['worker' => DohaPropertyReadContract::WORKER, 'video' => DohaPropertyReadContract::VIDEO] as $scope => $columns) {
            $role = $this->roles[$scope];
            $fields = implode(', ', array_diff($columns, ['draft_expires_at']));
            $this->admin->unprepared("DROP VIEW $role.properties");
            $this->admin->unprepared("CREATE VIEW $role.properties WITH (security_invoker=true) AS SELECT $fields FROM public.properties");
            $this->admin->unprepared("GRANT SELECT ON $role.properties TO $role");
            $this->asRole($scope, fn () => $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied($scope)));
            $this->admin->unprepared("CREATE OR REPLACE VIEW $role.properties WITH (security_invoker=true)
                AS SELECT $fields, draft_expires_at FROM public.properties");
            $this->asRole($scope, fn () => $this->assertTrue(app(DohaPropertyReadContract::class)->satisfied($scope)));
            $this->admin->unprepared("REVOKE SELECT (draft_expires_at) ON public.properties FROM $role");
            $this->asRole($scope, fn () => $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied($scope)));
            $this->admin->unprepared("GRANT SELECT (draft_expires_at) ON public.properties TO $role");
            $this->admin->unprepared("ALTER VIEW $role.properties SET (security_invoker=false)");
            $this->asRole($scope, fn () => $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied($scope)));
            $this->admin->unprepared("ALTER VIEW $role.properties SET (security_invoker=true)");
            $this->admin->unprepared("GRANT SELECT ON public.properties TO $role");
            $this->asRole($scope, fn () => $this->assertFalse(app(DohaPropertyReadContract::class)->satisfied($scope)));
        }
    }

    public function test_invoker_views_preserve_base_rls_and_deny_unapproved_columns(): void
    {
        $property = $this->property();
        foreach (['worker', 'video'] as $scope) {
            $role = $this->roles[$scope];
            $this->asRole($scope, function ($connection) {
                $this->denied(fn () => $connection->table('public.properties')->value('contact_phone'));
                $this->denied(fn () => $connection->table('public.users')->value('password'));
            });
            $this->admin->unprepared("ALTER POLICY {$role}_read ON public.properties USING (false)");
            $this->asRole($scope, fn () => $this->assertNull(Property::query()->find($property, ['id'])));
        }
    }

    private function property(array $changes = []): int
    {
        return $this->insert('properties', $changes + [
            'user_id' => $this->owner, 'title' => 'محل اصطناعي', 'description' => 'وصف عام لاختبار العرض المقيد.',
            'type' => 'shop', 'purpose' => 'sale', 'status' => 'published', 'review_status' => 'approved',
            'availability_status' => 'available', 'price' => 1000, 'currency' => 'YER', 'address' => 'عنوان اصطناعي',
            'latitude' => 15.35, 'longitude' => 44.2, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function embedding(int $property): CloudTaskEvent
    {
        $revision = (string) Str::uuid();
        $model = Property::withoutGlobalScopes()->findOrFail($property);
        $index = app(PropertySemanticIndex::class);
        $this->admin->table('public.property_search_embeddings')->insert([
            'property_id' => $property, 'revision' => $revision, 'model' => GeminiClient::EMBEDDING_MODEL,
            'fingerprint' => $index->fingerprint($index->text($model), $this->consent),
            'consent_decision_id' => $this->consent, 'updated_at' => now(),
        ]);
        return (new CloudTaskEvent)->forceFill(['payload' => ['property_id' => $property, 'revision' => $revision]]);
    }

    private function video(int $property): array
    {
        $id = (string) Str::uuid();
        $this->insert('listing_videos', [
            'id' => $id, 'actor_id' => $this->owner, 'draft_id' => $property, 'property_id' => $property,
            'file_key' => (string) Str::uuid(), 'sha256' => hash('sha256', 'synthetic'), 'bytes' => 9,
            'mime' => 'video/mp4', 'declared_duration_ms' => 1000, 'state' => 'received',
            'generation' => '1', 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $event = (new CloudTaskEvent)->forceFill([
            'payload' => ['upload_id' => $id], 'attempts' => 1,
            'run_token' => (string) Str::uuid(), 'lease_until' => now()->addMinutes(10),
        ]);
        return [$id, $event];
    }

    protected function tearDown(): void
    {
        if (isset($this->owner)) {
            $properties = $this->admin->table('public.properties')->where('user_id', $this->owner)->pluck('id');
            $this->admin->table('public.cloud_task_events')->whereIn('payload->property_id', $properties->map(fn ($id) => (string) $id)->all())->delete();
            $this->admin->table('public.ai_review_eligibilities')->where('user_id', $this->owner)->delete();
        }
        parent::tearDown();
    }
}
