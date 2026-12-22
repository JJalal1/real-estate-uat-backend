<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use App\Models\ListingEditorDraft;
use App\Models\ListingVideo;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

final class ListingVideoWorker
{
    public const MAX_FILE_ATTEMPTS = 9;

    public function __construct(
        private readonly CloudAssetStorageService $storage,
        private readonly ListingVideoTranscoder $transcoder,
    ) {}

    public function process(CloudTaskEvent $event): void
    {
        $video = $this->claim($event);
        if (!$video) return;
        $directory = sys_get_temp_dir().'/aqari-video-'.bin2hex(random_bytes(12));
        $ownedDirectory = false;
        $written = [];

        try {
            if (disk_free_space(sys_get_temp_dir()) < 150 * 1024 * 1024
                || ! mkdir($directory, 0700)) {
                throw new RuntimeException('video_workspace_unavailable');
            }
            $ownedDirectory = true;
            $this->assertClaim($video);
            $source = $directory.'/source';
            $this->storage->downloadListingIntake($video->sourcePath(), $video->generation, $video->bytes, $source);
            if (! hash_equals($video->sha256, hash_file('sha256', $source) ?: '')) {
                throw new RuntimeException('video_checksum_mismatch');
            }
            $this->assertClaim($video);
            $encoded = $this->transcoder->transcode($source, $directory);
            $renditions = [];
            foreach (['economy', 'standard'] as $quality) {
                $media = $encoded[$quality];
                if (!$media) continue;
                $this->assertClaim($video);
                $written[] = $path = $video->derivativePath("$quality.mp4");
                $this->storage->writePrivateFromFile($path, $media['file'], 'video/mp4');
                $renditions[$quality] = array_intersect_key($media, array_flip(['width', 'height', 'bytes']));
            }
            $this->assertClaim($video);
            $written[] = $poster = $video->derivativePath('poster.jpg');
            $this->storage->writePrivateFromFile($poster, $encoded['poster'], 'image/jpeg');

            DB::transaction(function () use ($video, $encoded, $renditions): void {
                $owner = $this->owner($video->actor_id);
                $row = ListingVideo::query()->lockForUpdate()->find($video->id);
                if (!$row || !$this->matchesClaim($row, $video) || !$this->ownsVideo($row, $owner)) {
                    throw new RuntimeException('video_claim_lost');
                }
                $row->update([
                    'state'=>'ready', 'renditions'=>$renditions, 'duration_ms'=>$encoded['duration_ms'],
                    'work_token'=>null, 'work_until'=>null,
                ]);
            });
        } catch (Throwable) {
            // Each attempt owns distinct keys. The remaining keys are recorded
            // by the attempt number, even if the worker dies mid-cleanup.
            foreach ($written as $path) {
                try { $this->storage->deletePrivate($path); } catch (Throwable) {}
            }
            ListingVideo::query()->whereKey($video->id)->where('work_token', $video->work_token)->update([
                'state'=>$event->attempts >= 3 || $video->attempt >= self::MAX_FILE_ATTEMPTS ? 'failed' : 'received',
                'work_token'=>null, 'work_until'=>null,
            ]);
            throw new RuntimeException('video_processing_failed');
        } finally {
            if ($ownedDirectory) File::deleteDirectory($directory);
        }
    }

    private function claim(CloudTaskEvent $event): ?ListingVideo
    {
        return DB::transaction(function () use ($event): ?ListingVideo {
            $hint = ListingVideo::query()->find($event->payload['upload_id'] ?? '');
            if (!$hint) return null;
            $owner = $this->owner($hint->actor_id);
            $row = ListingVideo::query()->lockForUpdate()->find($hint->id);
            if (!$row || !$row->active || !in_array($row->state, ['received', 'processing'], true)) return null;
            if ($row->work_until?->isFuture()) throw new RuntimeException('video_writer_active');
            if (!$row->generation || !$this->ownsVideo($row, $owner)) {
                $row->update(['state'=>'failed', 'work_token'=>null, 'work_until'=>null]);
                return null;
            }
            if ($row->attempt >= self::MAX_FILE_ATTEMPTS) {
                $row->update(['state'=>'failed']);
                return null;
            }
            $row->update([
                'state'=>'processing', 'attempt'=>$row->attempt+1, 'work_token'=>$event->run_token,
                'work_until'=>$event->lease_until,
            ]);
            return $row;
        });
    }

    private function owner(int $id): ?User
    {
        return User::query()->find($id, [
            'id', 'account_status', 'phone_verified_at', 'email_verified_at', 'identity_policy_version',
            'profile_completed_at', 'support_publication_hold_case_id',
        ]);
    }

    private function ownsVideo(ListingVideo $row, ?User $owner): bool
    {
        if (!$owner || !$owner->canManageExistingListings() || $owner->support_publication_hold_case_id !== null) return false;
        if ($row->property_id) {
            $property = Property::query()->find($row->property_id, ['id', 'user_id', 'status', 'review_status', 'availability_status']);
            return $property && (int) $property->user_id === $row->actor_id && $property->ownerCanEdit();
        }
        $draft = ListingEditorDraft::query()->find($row->draft_id, ['id', 'user_id', 'created_at', 'payload']);
        return $draft && $draft->user_id === $row->actor_id && $draft->created_at->gt(now()->subDays(7))
            && ($draft->payload['draft_kind'] ?? null) !== 'retired';
    }

    private function assertClaim(ListingVideo $video): void
    {
        $row = ListingVideo::find($video->id);
        if (!$row || !$this->matchesClaim($row, $video)) throw new RuntimeException('video_claim_lost');
    }

    private function matchesClaim(ListingVideo $row, ListingVideo $video): bool
    {
        return $row->active && $row->state === 'processing' && $row->work_token === $video->work_token
            && $row->work_until?->isFuture() === true;
    }
}
