<?php

namespace Tests\Postgres;

use App\Services\CloudAssetStorageService;
use App\Services\ListingImageService;
use App\Services\ListingMediaIntake;
use Illuminate\Support\Str;
use Tests\Support\IsolatedAiPostgresTestCase;

class CloudMediaWorkerRolePostgresTest extends IsolatedAiPostgresTestCase
{
    public function test_prepare_attaches_once_through_a_restricted_projection_without_reading_write_only_timestamp(): void
    {
        $owner = $this->insert('users', [
            'name' => 'Synthetic media owner', 'email' => $this->prefix.'@example.test',
            'password' => 'synthetic-unusable', 'account_status' => 'active',
            'identity_policy_version' => 2, 'profile_completed_at' => now(), 'email_verified_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $key = (string) Str::uuid();
        $payload = ['media_version' => 1, 'image_order' => [$key], 'fields' => ['title' => 'Preserved draft']];
        $draft = $this->insert('listing_editor_drafts', [
            'user_id' => $owner, 'client_key' => (string) Str::uuid(), 'revision' => 1,
            'payload' => json_encode($payload), 'images' => '{}', 'created_at' => now(), 'updated_at' => now()->subMinute(),
        ]);
        $id = (string) Str::uuid();
        $this->insert('listing_media_uploads', [
            'id' => $id, 'draft_id' => $draft, 'actor_id' => $owner, 'image_key' => $key,
            'state' => 'received', 'sha256' => hash('sha256', 'synthetic-image'), 'size' => 15,
            'mime' => 'image/jpeg', 'generation' => '1', 'expires_at' => now()->addHour(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $worker = $this->roles['worker'];
        $this->grantRead('worker', 'users', ['id', 'account_status', 'phone_verified_at', 'email_verified_at',
            'identity_policy_version', 'profile_completed_at', 'support_publication_hold_case_id']);
        $this->grantRead('worker', 'support_moderation_actions', [
            'id', 'user_id', 'scope', 'restriction_kind', 'lifted_at', 'expires_at',
        ]);
        $this->grantRead('worker', 'listing_editor_drafts', [
            'id', 'user_id', 'property_id', 'created_at', 'first_saved_us', 'images', 'payload', 'revision',
        ]);
        $this->admin->unprepared("GRANT UPDATE (id) ON public.users, $worker.users TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_lock ON public.users FOR UPDATE TO $worker USING (true) WITH CHECK (false)");
        $this->admin->unprepared("GRANT UPDATE (images,revision,updated_at) ON public.listing_editor_drafts TO $worker");
        $this->admin->unprepared("GRANT UPDATE (images,revision) ON $worker.listing_editor_drafts TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_draft_write ON public.listing_editor_drafts FOR UPDATE TO $worker USING (user_id = $owner) WITH CHECK (user_id = $owner)");
        $this->admin->unprepared("GRANT SELECT, UPDATE (state,original_path,updated_at) ON public.listing_media_uploads TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_uploads ON public.listing_media_uploads TO $worker USING (actor_id = $owner) WITH CHECK (actor_id = $owner)");
        $this->admin->unprepared("GRANT SELECT, INSERT ON public.cloud_task_events TO $worker");
        $this->admin->unprepared("CREATE POLICY {$worker}_events ON public.cloud_task_events TO $worker USING (kind LIKE 'media.%') WITH CHECK (kind LIKE 'media.%')");
        $path = 'editor-drafts/'.$owner.'/direct-'.$draft.'/'.$key.'.jpg';
        $storage = $this->mock(CloudAssetStorageService::class);
        $storage->shouldReceive('listingIntakeBytes')->once()->andReturn('synthetic-image');
        $images = $this->mock(ListingImageService::class);
        $prepared = ['path' => $path];
        $images->shouldReceive('prepareUpload')->once()->andReturn($prepared);
        $images->shouldReceive('writeUpload')->once()->with($prepared);
        $this->asRole('worker', function ($connection) use ($id, $draft): void {
            $this->assertSame($this->roles['worker'].', public, extensions', $connection->scalar('SHOW search_path'));
            $this->denied(fn () => $connection->table('public.listing_editor_drafts')->value('updated_at'));
            $this->denied(fn () => $connection->table('public.listing_editor_drafts')->where('id', $draft)->update(['payload' => '{}']));
            $this->denied(fn () => $connection->table('public.users')->value('password'));
            $this->denied(fn () => $connection->table('public.users')->value('email'));
            app(ListingMediaIntake::class)->prepare($id);
            app(ListingMediaIntake::class)->prepare($id);
        });
        $stored = $this->admin->table('public.listing_editor_drafts')->where('id', $draft)->first();
        $this->assertSame([$key => $path], json_decode($stored->images, true));
        $this->assertSame($payload, json_decode($stored->payload, true));
        $this->assertSame(2, (int) $stored->revision);
        $this->assertSame('ready', $this->admin->table('public.listing_media_uploads')->where('id', $id)->value('state'));
        $this->assertSame(1, $this->admin->table('public.cloud_task_events')->where('payload->upload_id', $id)->count());
        $this->assertTrue((bool) $this->admin->scalar("SELECT relrowsecurity FROM pg_class WHERE oid='public.listing_editor_drafts'::regclass"));
        $this->admin->unprepared("ALTER POLICY {$worker}_draft_write ON public.listing_editor_drafts USING (false)");
        $this->asRole('worker', function ($connection) use ($draft): void {
            $this->assertSame(0, $connection->table('public.listing_editor_drafts')->where('id', $draft)->update(['images' => '{}', 'revision' => 99]));
        });
        $this->assertSame(2, (int) $this->admin->table('public.listing_editor_drafts')->where('id', $draft)->value('revision'));
        $this->admin->table('public.cloud_task_events')->where('payload->upload_id', $id)->delete();
    }
}
