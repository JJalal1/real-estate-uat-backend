<?php

namespace Tests\Feature;

use App\Models\CloudTaskEvent;
use App\Models\ListingEditorDraft;
use App\Models\ListingVideo;
use App\Models\User;
use App\Services\CloudAssetStorageService;
use App\Services\CloudTaskTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ListingVideoContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_direct_draft_upload_is_idempotent_and_the_video_lane_is_fenced(): void
    {
        config([
            'app.key'=>'base64:'.base64_encode(random_bytes(32)),
            'cloud_events.dispatch'=>true, 'cloud_events.receive'=>true,
            'cloud_events.signing_key'=>str_repeat('g', 32), 'listing_video.signing_key'=>str_repeat('v', 32),
            'listing_video.uploads'=>true, 'listing_video.process'=>true, 'listing_video.playback'=>true,
            'services.supabase_storage.enabled'=>true, 'services.uat_storage_provider'=>'gcs',
        ]);
        Http::preventStrayRequests();
        $storage = Mockery::mock(CloudAssetStorageService::class);
        $this->instance(CloudAssetStorageService::class, $storage);
        $finder = new ExecutableFinder;
        if (!$finder->find('ffmpeg') || !$finder->find('ffprobe')) $this->markTestSkipped('Video workers require the native codecs.');
        $file = tempnam(sys_get_temp_dir(), 'aqari-contract-');
        $this->beforeApplicationDestroyed(fn () => unlink($file));
        (new Process(['ffmpeg', '-nostdin', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i',
            'testsrc2=size=320x180:rate=12', '-t', '1', '-threads', '1', '-c:v', 'libx264', '-f', 'mp4', $file
        ]))->mustRun();
        $bytes = file_get_contents($file);
        $session = 'https://storage.googleapis.com/upload/storage/v1/b/private-fixture/o?upload_id=unit';
        $storage->shouldReceive('startListingIntake')->once()->andReturn($session);
        $storage->shouldReceive('listingIntakeOffset')->once()->with($session, strlen($bytes))->andReturn(4);
        $storage->shouldReceive('listingIntakeMetadata')->once()->andReturn([
            'size'=>strlen($bytes), 'mime'=>'video/mp4', 'generation'=>'100',
        ]);
        $storage->shouldReceive('downloadListingIntake')->once()->andReturnUsing(
            fn ($path, $generation, $size, $target) => file_put_contents($target, $bytes)
        );
        $storage->shouldReceive('writePrivateFromFile')->twice();
        [$owner, $headers] = $this->actor();
        [, $stranger] = $this->actor();
        $draft = ListingEditorDraft::create(['user_id'=>$owner->id, 'client_key'=>(string) Str::uuid(),
            'revision'=>1, 'images'=>[], 'payload'=>['draft_kind'=>'recovery']]);
        $base = "/api/listing-editor-drafts/$draft->client_key/video";
        $issue = $base.'/files/'.Str::uuid();
        $input = ['bytes'=>strlen($bytes), 'duration_ms'=>1000, 'mime'=>'video/mp4', 'sha256'=>hash('sha256', $bytes)];
        $this->putJson($issue, $input, $stranger)->assertNotFound();
        $this->putJson($issue, $input, $headers + ['Origin'=>'https://invalid.test'])->assertForbidden();
        $id = $this->putJson($issue, $input, $headers)->assertOk()->assertJsonPath('data.upload_url', $session)->json('data.id');
        $this->putJson($issue, $input, $headers)->assertOk()->assertJsonPath('data.id', $id);
        $this->postJson("$base/$id/offset", [], $headers)->assertOk()->assertJsonPath('data.offset', 4);
        $this->getJson($base, $headers)->assertOk()->assertJsonMissingPath('data.video.upload_url');
        $this->assertStringNotContainsString($session, ListingVideo::findOrFail($id)->getRawOriginal('session_uri'));
        $this->postJson("$base/$id/complete", [], $headers)->assertOk()->assertJsonPath('data.state', 'received');
        $this->postJson("$base/$id/complete", [], $headers)->assertOk()->assertJsonPath('data.state', 'received');

        $event = CloudTaskEvent::query()->where('kind', 'video.process')->sole();
        $payload = ['id'=>$event->id, 'delivery'=>1];
        $transport = app(CloudTaskTransport::class);
        config(['cloud_events.worker_only'=>true]);
        $worker = '/api/internal/cloud-events';
        $this->postJson($worker, $payload, ['X-Aqer-Event-Signature'=>$transport->signature($event->id, 1)])->assertNotFound();
        config(['listing_video.worker_only'=>true]);
        $videoSignature = ['X-Aqer-Event-Signature'=>$transport->signature($event->id, 1, true)];
        $this->postJson($worker, $payload, $videoSignature)->assertNoContent();
        $this->postJson($worker, $payload, $videoSignature)->assertNoContent();
        config(['cloud_events.worker_only'=>false, 'listing_video.worker_only'=>false]);
        $this->getJson($base, $headers)->assertOk()->assertJsonPath('data.video.state', 'ready')
            ->assertJsonPath('data.video.review', 'pending');
        $this->get("/api/listing-videos/$id/economy", $stranger)->assertNotFound();
        $this->get("/api/listing-videos/$id/economy")->assertNotFound();
        $storage->shouldReceive('readPrivateRange')->once()->with("listing-video-output/$id/1/economy.mp4", 0, 1)->andReturn('aa');
        $ready = ListingVideo::findOrFail($id);
        $this->get("/api/listing-videos/$id/economy", $headers + ['Range'=>'bytes=0-1'])
            ->assertStatus(206)->assertHeader('Content-Range', 'bytes 0-1/'.$ready->renditions['economy']['bytes']);
        $this->get("/api/listing-videos/$id/economy", $headers + ['Range'=>'bytes=1-0'])->assertStatus(416);

        $this->deleteJson("$base/$id", [], $headers)->assertNoContent();
        $this->assertFalse(ListingVideo::findOrFail($id)->active);
        $this->get("/api/listing-videos/$id/economy", $headers)->assertNotFound();
        $this->assertDatabaseCount('properties', 0);
        if (DB::getDriverName() === 'pgsql') {
            $this->assertTrue(DB::selectOne("SELECT relrowsecurity FROM pg_class WHERE oid = 'listing_videos'::regclass")->relrowsecurity);
        }
    }

    public function test_reconcile_recovers_an_exhausted_writer_and_retires_only_unheld_storage(): void
    {
        [$owner] = $this->actor();
        $draft = ListingEditorDraft::create([
            'user_id'=>$owner->id, 'client_key'=>(string) Str::uuid(), 'revision'=>1, 'payload'=>[], 'images'=>[],
        ]);
        $video = ListingVideo::create([
            'actor_id'=>$owner->id, 'draft_id'=>$draft->id, 'state'=>'processing', 'attempt'=>2,
            'generation'=>'100', 'file_key'=>(string) Str::uuid(), 'work_until'=>now()->subMinutes(20),
            'work_token'=>(string) Str::uuid(), 'bytes'=>1000, 'declared_duration_ms'=>1000,
            'sha256'=>str_repeat('a', 64), 'mime'=>'video/mp4', 'expires_at'=>now()->addHour(),
        ]);
        ListingVideo::query()->whereKey($video->id)->update(['updated_at'=>now()->subMinutes(30)]);
        $storage = Mockery::mock(CloudAssetStorageService::class);
        $this->instance(CloudAssetStorageService::class, $storage);
        $intake = app(\App\Services\ListingVideoIntake::class);
        $this->assertSame(1, $intake->reconcile(25));
        $this->assertSame('failed', $video->fresh()->state);
        $this->assertNull($video->fresh()->work_token);
        $intake->cleanup($video->id); // Original remains available for an explicit retry.

        $video->update(['active'=>false, 'retired_at'=>now()]);
        $hold = DB::table('privacy_retention_holds')->insertGetId([
            'user_id'=>$owner->id, 'category'=>'R14', 'authority_reference'=>'synthetic',
            'placed_at'=>now(),
        ]);
        $this->assertSame(1, $intake->reconcile(25));
        $this->assertSame(1, $intake->reconcile(25));
        $this->assertSame(1, CloudTaskEvent::where('kind', 'video.cleanup')->count());
        $intake->cleanup($video->id);
        $this->assertNull($video->fresh()->cleaned_at);
        DB::table('privacy_retention_holds')->where('id', $hold)->update(['released_at'=>now()]);
        $storage->shouldReceive('clearListingIntake')->once()->with($video->sourcePath(), null);
        $storage->shouldReceive('deletePrivate')->times(6);
        $intake->cleanup($video->id);
        $this->assertNotNull($video->fresh()->cleaned_at);
    }

    private function actor(): array
    {
        $actor = User::factory()->create(['account_status'=>'active', 'phone_verified_at'=>now(), 'profile_completed_at'=>now()]);
        $token = Str::random(48);
        $actor->apiTokens()->create([
            'name'=>'local test', 'token_hash'=>hash('sha256', $token),
            'token_prefix'=>substr($token, 0, 12), 'expires_at'=>now()->addHour(),
        ]);
        return [$actor, ['Authorization'=>'Bearer '.$token, 'Accept'=>'application/json']];
    }
}
