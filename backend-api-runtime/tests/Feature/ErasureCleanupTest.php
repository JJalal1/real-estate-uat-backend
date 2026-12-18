<?php

namespace Tests\Feature;

use App\Models\AccountVerificationProfile;
use App\Models\ListingEditorDraft;
use App\Models\ListingVideo;
use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportCaseMessage;
use App\Models\User;
use App\Services\AccountErasureService;
use App\Services\CloudAssetStorageService;
use App\Services\ErasureCleanup;
use App\Services\ListingVideoIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ErasureCleanupTest extends TestCase
{
    use RefreshDatabase;

    public function test_physical_photo_proof_and_all_configured_derivatives_require_explicit_due_rules(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $other = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $property = $this->listing($owner);
        $sharedProperty = $this->listing($other);
        $original = 'listing-originals/'.$property->id.'/removed.jpg';
        $shared = 'listing-originals/'.$property->id.'/linked.jpg';
        $proof = 'listing_proofs/'.$property->id.'/document.pdf';
        $property->images()->create(['path' => $original]);
        $property->images()->create(['path' => $shared]);
        $sharedProperty->images()->create(['path' => $shared]);
        $property->documents()->create(['uploaded_by_user_id' => $owner->id, 'path' => $proof, 'original_name' => 'document.pdf']);
        $v1 = 'listing-display/v1/'.hash('sha256', $original).'/card.jpg';
        $previous = str_repeat('a', 64);
        $old = 'listing-display/v2-wm-'.substr($previous, 0, 20).'/'.hash('sha256', $original).'/thumb.jpg';
        Storage::disk('local')->put($original, 'isolated');
        Storage::disk('local')->put($shared, 'shared');
        Storage::disk('local')->put($proof, 'fixture');
        Storage::disk('local')->put($v1, 'derived');
        Storage::disk('local')->put($old, 'older derivative');
        $this->erase($owner);

        config(['privacy_retention.rules' => ['R05' => ['days' => 0], 'R06' => ['days' => 0]]]);
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        $this->assertDatabaseCount('privacy_erasure_cleanup_work', 0);
        Storage::disk('local')->assertExists([$original, $shared, $proof, $v1, $old]);

        $this->approve(['R05' => 2, 'R06' => 2]);
        config(['privacy_retention.retired_image_watermark_hashes' => $previous]);
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertExists([$original, $proof, $v1, $old]);

        $this->travel(3)->days();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertMissing([$original, $proof, $v1, $old]);
        Storage::disk('local')->assertExists($shared);
        $this->assertSame(1, $sharedProperty->images()->where('path', $shared)->count());
        $this->assertSame('archived', $property->fresh()->status);
        $this->assertSame(3, (int) DB::table('privacy_erasure_cleanup_work')->sum('purged_count'));
    }

    public function test_documented_hold_defers_kyc_and_media_then_releases_into_the_same_work_items(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $profile = AccountVerificationProfile::create([
            'user_id' => $owner->id, 'type' => AccountVerificationProfile::TYPE_OWNER,
            'status' => AccountVerificationProfile::STATUS_APPROVED, 'submitted_at' => now(),
        ]);
        $kyc = 'account_verification/'.$owner->id.'/id.jpg';
        $profile->documents()->create(['kind' => 'identity_document', 'path' => $kyc,
            'original_name' => 'id.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 7]);
        $draftPath = 'editor-drafts/'.$owner->id.'/legacy/preview.jpg';
        $draft = ListingEditorDraft::create(['user_id' => $owner->id, 'client_key' => (string) Str::uuid(),
            'revision' => 1, 'payload' => ['fields' => ['title' => 'draft']], 'images' => ['synthetic' => $draftPath]]);
        $video = ListingVideo::create([
            'actor_id' => $owner->id, 'draft_id' => $draft->id, 'state' => 'ready', 'attempt' => 1,
            'file_key' => (string) Str::uuid(), 'active' => true, 'bytes' => 100, 'declared_duration_ms' => 1000,
            'sha256' => str_repeat('b', 64), 'mime' => 'video/mp4', 'expires_at' => now()->addHour(),
        ]);
        $source = $video->sourcePath();
        $derivative = $video->derivativePath('standard.mp4');
        $photo = 'professional-display/v1/'.$owner->id.'/profile.jpg';
        $owner->forceFill(['public_professional_photo_path' => $photo])->save();
        foreach ([$kyc, $draftPath, $source, $derivative, $photo] as $path) Storage::disk('local')->put($path, 'fixture');
        $this->partialMock(CloudAssetStorageService::class)->shouldReceive('clearListingIntake')->once()
            ->with($source, null)->andReturnUsing(fn () => Storage::disk('local')->delete($source));

        $hold = ['user' => $owner->id, 'category' => 'R14', '--authority' => 'fixture-hold'];
        $this->artisan('privacy:hold', $hold)->assertSuccessful();
        $this->artisan('privacy:hold', $hold)->assertSuccessful();
        $this->assertDatabaseCount('privacy_retention_holds', 1);
        $this->approve(['R04' => 0, 'R05' => 0, 'R06' => 0]);
        $this->erase($owner);
        app(ListingVideoIntake::class)->cleanup($video->id);
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertExists([$kyc, $draftPath, $source, $derivative, $photo]);
        $this->assertNull($owner->fresh()->public_professional_photo_path);
        $this->assertDatabaseHas('privacy_erasure_cleanup_work', ['resource' => 'verification', 'status' => 'deferred']);

        $id = DB::table('privacy_retention_holds')->value('id');
        $release = ['user' => $owner->id, 'category' => 'R14', '--authority' => 'fixture-release', '--release' => $id];
        $this->artisan('privacy:hold', $release)->assertSuccessful();
        $this->artisan('privacy:hold', $release)->assertSuccessful();
        $this->assertDatabaseHas('privacy_retention_holds', ['id' => $id, 'release_authority_reference' => 'fixture-release']);
        $this->travel(2)->hours();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertMissing([$kyc, $draftPath, $source, $derivative, $photo]);
        $this->assertDatabaseHas('privacy_erasure_cleanup_work', ['resource' => 'professional_photo',
            'status' => 'completed', 'protected_asset_path' => null]);
        $this->assertNotNull($video->fresh()->cleaned_at);
        $this->assertDatabaseMissing('listing_editor_drafts', ['id' => $draft->id]);
        $this->assertDatabaseMissing('account_verification_profiles', ['id' => $profile->id]);
    }

    public function test_existing_rights_and_an_unresolved_report_protect_media_while_independent_files_are_removed(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $counterparty = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $contracted = $this->listing($owner);
        $reported = $this->listing($owner);
        $independent = $this->listing($owner);
        $thread = DB::table('message_threads')->insertGetId(['conversation_key' => 'fixture-contract']);
        DB::table('property_agreements')->insert([
            'reference' => 'fixture-contract', 'property_id' => $contracted->id, 'message_thread_id' => $thread,
            'requester_user_id' => $counterparty->id, 'advertiser_user_id' => $owner->id,
            'transaction_type' => 'sale', 'status' => 'accepted', 'created_by_user_id' => $owner->id, 'accepted_at' => now(),
        ]);
        SupportCase::query()->create([
            'reference' => 'fixture-report', 'kind' => 'report', 'requester_user_id' => $counterparty->id,
            'subject' => 'fixture', 'description' => 'fixture evidence', 'target_type' => 'listing',
            'target_id' => $reported->id, 'status' => 'under_review', 'sla_due_at' => now()->addHour(),
        ]);
        $paths = [];
        foreach ([$contracted, $reported, $independent] as $property) {
            $path = 'listing-originals/'.$property->id.'/preview.jpg';
            $property->images()->create(['path' => $path]);
            Storage::disk('local')->put($path, 'fixture');
            $paths[] = $path;
        }
        $protectedVideo = $this->listedVideo($owner, $contracted);
        $unlinkedVideo = $this->listedVideo($owner, $independent);
        Storage::disk('local')->put($protectedVideo->sourcePath(), 'fixture protected video');
        Storage::disk('local')->put($unlinkedVideo->sourcePath(), 'fixture unlinked video');
        $this->partialMock(CloudAssetStorageService::class)->shouldReceive('clearListingIntake')->once()
            ->with($unlinkedVideo->sourcePath(), null)
            ->andReturnUsing(fn () => Storage::disk('local')->delete($unlinkedVideo->sourcePath()));
        $this->approve(['R05' => 0, 'R06' => 0, 'R07' => 0]);
        $this->erase($owner);
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertExists([$paths[0], $paths[1]]);
        Storage::disk('local')->assertMissing($paths[2]);
        Storage::disk('local')->assertExists($protectedVideo->sourcePath());
        Storage::disk('local')->assertMissing($unlinkedVideo->sourcePath());
        $this->assertNull($protectedVideo->fresh()->cleaned_at);
        $this->assertNotNull($unlinkedVideo->fresh()->cleaned_at);
        $this->assertDatabaseHas('property_agreements', ['reference' => 'fixture-contract', 'status' => 'accepted']);
        $this->assertDatabaseHas('support_cases', ['reference' => 'fixture-report', 'status' => 'under_review']);
        $this->assertDatabaseHas('privacy_erasure_cleanup_work', ['resource' => 'images', 'status' => 'deferred', 'purged_count' => 1]);
    }

    public function test_resolved_unrelated_attachments_are_purged_without_deleting_the_support_history(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $case = SupportCase::query()->create([
            'reference' => 'fixture-resolved', 'kind' => 'support_ticket', 'requester_user_id' => $owner->id,
            'subject' => 'fixture', 'description' => 'unrelated help', 'status' => 'resolved',
            'resolved_at' => now()->subDays(3), 'sla_due_at' => now()->subDays(3),
        ]);
        $message = SupportCaseMessage::query()->create([
            'support_case_id' => $case->id, 'actor_role' => 'requester', 'actor_user_id' => $owner->id,
            'body' => 'fixture', 'created_at' => now()->subDays(4),
        ]);
        $path = 'support-evidence/isolated-fixture.pdf';
        Storage::disk('local')->put($path, 'fixture receipt');
        $id = DB::table('support_case_files')->insertGetId([
            'support_case_message_id' => $message->id, 'private_path' => $path, 'name' => 'fixture.pdf', 'mime' => 'application/pdf',
        ]);
        $this->erase($owner);
        $this->approve(['R07' => 2]);
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertExists($path);
        $this->travel(3)->days();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('support_case_files', ['id' => $id]);
        $this->assertDatabaseHas('support_cases', ['id' => $case->id, 'status' => 'resolved']);
        $this->assertDatabaseHas('support_case_messages', ['id' => $message->id]);
    }

    public function test_failed_physical_delete_keeps_its_pointer_and_retries_idempotently(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['account_status' => User::STATUS_ACTIVE]);
        $property = $this->listing($owner);
        $path = 'listing-originals/'.$property->id.'/preview.jpg';
        Storage::disk('local')->put($path, 'fixture');
        $image = $property->images()->create(['path' => $path]);
        $this->erase($owner);
        $this->approve(['R05' => 0]);

        $storage = app(CloudAssetStorageService::class);
        $temporary = $this->partialMock(CloudAssetStorageService::class);
        $temporary->shouldReceive('deletePrivate')->andReturnUsing(function (string $asset) use ($path, $storage): void {
            if ($asset === $path) throw new RuntimeException('synthetic unavailable storage');
            $storage->deletePrivate($asset);
        });
        $this->artisan('privacy:purge-erased')->assertFailed();
        $this->assertDatabaseHas('property_images', ['id' => $image->id, 'path' => $path]);
        $this->assertDatabaseHas('privacy_erasure_cleanup_work', ['resource' => 'images', 'status' => 'retry', 'failure_count' => 1]);

        $this->app->instance(CloudAssetStorageService::class, $storage);
        $this->travel(20)->minutes();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        $this->artisan('privacy:purge-erased')->assertSuccessful();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseMissing('property_images', ['id' => $image->id]);
        $this->assertDatabaseHas('privacy_erasure_cleanup_work', ['resource' => 'images', 'status' => 'completed',
            'failure_count' => 1, 'purged_count' => 1, 'approval_reference' => 'fixture-retention']);
    }

    private function approve(array $days): void
    {
        config(['privacy_retention.cleanup_enabled' => true, 'privacy_retention.approval_reference' => 'fixture-retention',
            'privacy_retention.rules' => array_map(fn (int $days): array => ['days' => $days, 'purge' => true], $days)]);
    }

    private function erase(User $owner): void
    {
        app(AccountErasureService::class)->erase($owner, Request::create('/api/account', 'DELETE'));
    }

    private function listing(User $owner): Property
    {
        return Property::query()->create([
            'user_id' => $owner->id, 'title' => 'Synthetic listing', 'description' => 'fixture',
            'purpose' => 'sale', 'type' => 'apartment', 'price' => 100, 'currency' => 'YER',
            'latitude' => 15.37, 'longitude' => 44.19, 'address' => 'fixture',
            'status' => 'published', 'review_status' => 'approved', 'availability_status' => 'available', 'published_at' => now(),
        ]);
    }

    private function listedVideo(User $owner, Property $property): ListingVideo
    {
        return ListingVideo::create([
            'actor_id' => $owner->id, 'draft_id' => $property->id, 'property_id' => $property->id,
            'state' => 'ready', 'attempt' => 1, 'file_key' => (string) Str::uuid(), 'active' => true,
            'bytes' => 100, 'declared_duration_ms' => 1000, 'sha256' => str_repeat('c', 64),
            'mime' => 'video/mp4', 'expires_at' => now()->addHour(),
        ]);
    }
}
