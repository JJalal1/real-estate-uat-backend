<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use App\Models\ListingEditorDraft;
use App\Models\ListingVideo;
use App\Models\Property;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Throwable;

final class ListingVideoIntake
{
    public const MIMES = ['video/mp4', 'video/quicktime', 'video/webm'];

    public function __construct(
        private readonly ListingEditorDraftService $drafts,
        private readonly CloudAssetStorageService $storage,
        private readonly CloudEventOutbox $events,
        private readonly PrivacyRetention $retention,
    ) {}

    public static function enabled(): bool
    {
        return config('listing_video.uploads') && config('cloud_events.dispatch')
            && config('services.supabase_storage.enabled') && config('services.uat_storage_provider') === 'gcs'
            && app(CloudTaskTransport::class)->hasSigningKey(true);
    }

    public function issue(User $actor, string $key, string $fileKey, array $input, ?string $origin): array
    {
        abort_unless(self::enabled(), 404);
        $origins = array_map('trim', explode(',', (string) config('cloud_events.upload_origins')));
        $origin ??= $origins[0] ?: null;
        if ($origin !== null) {
            abort_unless(in_array($origin, $origins, true) && preg_match('#^https://[a-zA-Z0-9.-]+(?::[0-9]+)?$#D', $origin), 403);
        }
        $video = DB::transaction(function () use ($actor, $key, $fileKey, $input) {
            $draft = $this->editable($actor, $key);
            $existing = ListingVideo::query()->where('draft_id', $draft->id)->where('file_key', $fileKey)->first();
            if ($existing) {
                abort_unless($existing->active && $existing->sha256 === $input['sha256']
                    && $existing->bytes === $input['bytes'] && $existing->mime === $input['mime']
                    && $existing->declared_duration_ms === $input['duration_ms'], 409);
                return $existing;
            }
            // One pending replacement per draft. The attached video stays intact
            // until its owner commits the replacement in the listing editor.
            $pending = $this->pendingForDraft($draft, true);
            if ($pending) $this->retire($pending);
            abort_if(ListingVideo::query()->where('actor_id', $actor->id)->where('active', true)
                ->whereIn('state', ['issued', 'received', 'processing'])->count() >= 6, 429);
            $video = ListingVideo::create([
                'draft_id'=>$draft->id, 'actor_id'=>$actor->id, 'file_key'=>$fileKey,
                'bytes'=>$input['bytes'], 'declared_duration_ms'=>$input['duration_ms'],
                'sha256'=>$input['sha256'], 'mime'=>$input['mime'],
                'expires_at'=>now()->addDay()->min($this->drafts->firstSavedAt($draft)->addDays(7)),
            ]);
            $this->events->record('video.expire', $video->id, ['upload_id'=>$video->id], $video->expires_at, false);
            return $video;
        });

        return DB::transaction(function () use ($actor, $key, $video, $origin) {
            $draft = $this->editable($actor, $key);
            $row = $this->findInDraft($draft, $video->id, true);
            if ($row->state !== 'issued') return $row->statusData(true);
            abort_if($row->expires_at->isPast(), 410);
            if (!$row->session_uri) {
                try {
                    $session = $this->storage->startListingIntake($row->sourcePath(), $row->bytes, $row->mime, $origin);
                } catch (Throwable) {
                    abort(503, 'تعذّر تجهيز جلسة رفع الفيديو. أعد المحاولة.');
                }
                $row->update(['session_uri'=>$session]);
            }
            return $row->statusData() + ['upload_url'=>$row->session_uri];
        });
    }

    public function offset(User $actor, string $key, string $id): int
    {
        abort_unless(self::enabled(), 404);
        $row = DB::transaction(fn () => $this->findInDraft($this->editable($actor, $key), $id, true));
        if (in_array($row->state, ['received', 'processing', 'ready'], true)) return $row->bytes;
        abort_if($row->expires_at->isPast(), 410);
        abort_unless($row->state === 'issued' && $row->session_uri, 409);
        try {
            return $this->storage->listingIntakeOffset($row->session_uri, $row->bytes);
        } catch (Throwable) {
            abort(503, 'تعذّر تأكيد موضع رفع الفيديو.');
        }
    }

    public function complete(User $actor, string $key, string $id): array
    {
        abort_unless(self::enabled(), 404);
        $initial = DB::transaction(fn () => $this->findInDraft($this->editable($actor, $key), $id, true));
        if ($initial->state !== 'issued') return $initial->statusData(true);
        abort_if($initial->expires_at->isPast(), 410);
        try {
            $object = $this->storage->listingIntakeMetadata($initial->sourcePath());
        } catch (Throwable) {
            abort(503, 'تعذّر تأكيد استلام الفيديو.');
        }
        abort_unless($object, 409, 'لم يكتمل رفع الفيديو بعد.');
        $row = DB::transaction(function () use ($actor, $key, $id, $object) {
            $row = $this->findInDraft($this->editable($actor, $key), $id, true);
            if ($row->state !== 'issued') return $row;
            abort_if($row->expires_at->isPast(), 410);
            if ($object['size'] !== $row->bytes || $object['mime'] !== $row->mime) {
                $row->update(['state'=>'failed']);
                $this->events->record('video.cleanup', $row->id.':invalid', ['upload_id'=>$row->id], immediate: false);
            } else {
                $row->update(['generation'=>$object['generation'], 'state'=>'received']);
                $this->events->record('video.process', $row->id, ['upload_id'=>$row->id]);
            }
            return $row;
        });
        abort_if($row->state === 'failed', 422, 'حجم الفيديو أو نوعه لا يطابق الملف المختار.');

        return $row->statusData(true);
    }

    public function remove(User $actor, string $key, string $id): void
    {
        DB::transaction(function () use ($actor, $key, $id): void {
            $draft = $this->editable($actor, $key);
            $row = $this->findInDraft($draft, $id, true, activeOnly: false);
            if ($row->active) $this->retire($row);
        });
    }

    public function forDraft(ListingEditorDraft $draft): ?ListingVideo
    {
        $pending = $this->pendingForDraft($draft);
        if ($pending || !$draft->property_id) return $pending;
        $attached = $this->forProperty($draft->property_id);
        return $attached?->actor_id === $draft->user_id ? $attached : null;
    }

    public function retry(User $actor, string $key, string $id): array
    {
        abort_unless(self::enabled(), 404);
        return DB::transaction(function () use ($actor, $key, $id): array {
            $row = $this->findInDraft($this->editable($actor, $key), $id, true);
            if ($row->state !== 'failed') return $row->statusData(true);
            abort_unless($row->generation && !$row->cleaned_at && $row->attempt < ListingVideoWorker::MAX_FILE_ATTEMPTS, 409);
            $row->update(['state'=>'received']);
            $this->events->record('video.process', $row->id.':retry:'.$row->attempt, ['upload_id'=>$row->id]);
            return $row->statusData();
        });
    }

    public function forProperty(int $id, bool $lock = false): ?ListingVideo
    {
        $query = ListingVideo::query()->where('property_id', $id)->where('active', true);
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    /** Runs with both editor and account locks held by the listing save. */
    public function attach(ListingEditorDraft $draft, Property $property): void
    {
        $pending = $this->pendingForDraft($draft, true);
        if (!$pending) return;
        abort_unless($pending->actor_id === (int) $property->user_id, 403);
        $previous = $this->forProperty($property->id, true);
        if ($previous) $this->retire($previous);
        $pending->update(['property_id'=>$property->id]);
    }

    public function assertReadyToSubmit(Property $property): void
    {
        $attached = $this->forProperty($property->id, true);
        if ($attached && ($attached->state !== 'ready' || $attached->review === 'rejected' || $attached->actor_id !== (int) $property->user_id)) {
            throw new ConflictHttpException('أكمل تجهيز الفيديو أو أزله قبل الإرسال.');
        }
        $pending = ListingVideo::query()->where('active', true)->whereNull('property_id')
            ->where('actor_id', $property->user_id)
            ->whereIn('draft_id', ListingEditorDraft::query()->where('property_id', $property->id)->select('id'))->exists();
        if ($pending) throw new ConflictHttpException('احفظ تعديل الفيديو في الإعلان قبل الإرسال.');
        if ($attached) $attached->update(['review'=>'pending', 'reviewed_at'=>null, 'reviewed_by'=>null]);
    }

    public function assertReadyToPublish(Property $property): void
    {
        $row = $this->forProperty($property->id, true);
        if ($row && ($row->actor_id !== (int) $property->user_id || $row->state !== 'ready' || $row->review !== 'approved')) {
            throw new ConflictHttpException('اعتماد الفيديو الحالي مطلوب قبل نشر الإعلان.');
        }
    }

    public function retireProperty(Property $property): void
    {
        $row = $this->forProperty($property->id, true);
        if ($row) $this->retire($row);
    }

    public function retireDraft(ListingEditorDraft $draft): void
    {
        if (!$draft->exists) return;
        $row = $this->pendingForDraft($draft, true);
        if ($row) $this->retire($row);
    }

    public function retireAccount(User $user): void
    {
        $rows = ListingVideo::query()->where('actor_id', $user->id)->where('active', true)->lockForUpdate()->get();
        foreach ($rows as $row) $this->retire($row);
    }

    public function reconcile(int $limit): int
    {
        $ids = ListingVideo::query()->whereNull('cleaned_at')
            ->where(fn ($query) => $query->whereNotNull('session_uri')->orWhereNotIn('actor_id',
                User::query()->where('account_status', User::STATUS_DELETED)->select('id')))
            ->where(fn ($query) => $query->whereNull('work_until')->orWhere('work_until', '<=', now()))
            ->where(fn ($query) => $query->where('active', false)
                ->orWhere(fn ($stale) => $stale->whereIn('state', ['issued', 'failed', 'expired'])->where('expires_at', '<=', now()))
                ->orWhere(fn ($writer) => $writer->whereIn('state', ['received', 'processing'])->where('updated_at', '<=', now()->subMinutes(15))))
            ->orderBy('updated_at')->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            DB::transaction(function () use ($id): void {
                $row = ListingVideo::query()->lockForUpdate()->find($id);
                if (!$row || $row->cleaned_at || $row->work_until?->isFuture()) return;
                if ($row->active && in_array($row->state, ['received', 'processing'], true)) {
                    if (CloudTaskEvent::query()->where('kind', 'video.process')->where('payload->upload_id', $id)
                        ->whereIn('state', ['pending', 'running'])->exists()) {
                        $row->touch();
                        return;
                    }
                    $row->update(['state'=>'failed', 'work_until'=>null, 'work_token'=>null]);
                }
                if (!$row->active || ($row->expires_at->isPast() && in_array($row->state, ['issued', 'failed', 'expired'], true))) {
                    // A later run can revisit rows skipped for legal hold or evidence retention.
                    $this->events->record('video.cleanup', $id.':sweep:'.now()->format('YmdH'),
                        ['upload_id'=>$id], immediate: false);
                }
                $row->touch();
            });
        }

        return $ids->count();
    }

    public function cleanup(string $id, bool $expire = false): void
    {
        DB::transaction(function () use ($id, $expire): void {
            $row = ListingVideo::query()->lockForUpdate()->find($id);
            if (!$row) return;
            if (($expire || $row->active) && in_array($row->state, ['issued', 'failed'], true) && $row->expires_at->isPast()) {
                $row->update(['state'=>'expired']);
            }
            if ($row->cleaned_at || ($row->active && $row->state !== 'expired'
                    && ($row->state !== 'failed' || $row->generation))) return;
            if ($row->work_until?->isFuture()) throw new \RuntimeException('video_cleanup_waits_for_writer');

            if ($row->session_uri) {
                $this->storage->revokeListingIntake($row->session_uri);
                $row->update(['session_uri'=>null]);
            }
            // The video worker intentionally cannot inspect financing or ownership
            // evidence. Erased accounts are handed to the API-role retention sweep.
            if (User::query()->whereKey($row->actor_id)->where('account_status', User::STATUS_DELETED)->exists()
                || $this->retainedAsEvidence($row)) return;
            $this->removeStoredVideo($row);
        });
    }

    /** Called by the approved retention sweep while the owner row is locked. */
    public function purgeErased(string $id, User $owner): bool
    {
        $row = ListingVideo::query()->where('actor_id', $owner->id)->lockForUpdate()->findOrFail($id);
        if ($row->cleaned_at) return true;
        if ($owner->account_status !== User::STATUS_DELETED || $row->active || $row->work_until?->isFuture()
            || !$this->retention->mayPurge($row->property_id ? 'R05' : 'R04', $owner->id, $row->retired_at)
            || $this->retainedAsEvidence($row, centrallyApproved: true)) return false;
        if ($row->property_id && app(ErasureCleanupRights::class)->listingIsProtected($owner,
            Property::withoutGlobalScopes()->lockForUpdate()->find($row->property_id))) return false;

        if ($row->session_uri) $this->storage->revokeListingIntake($row->session_uri);
        $this->removeStoredVideo($row);

        return true;
    }

    private function retainedAsEvidence(ListingVideo $row, bool $centrallyApproved = false): bool
    {
        if ($this->retention->held('R05', $row->actor_id) || $this->retention->held('R07', $row->actor_id)
            || $this->retention->held('R04', $row->actor_id)) return true;
        $reports = \App\Models\SupportCase::query()->where('listing_video_id', $row->id);
        if ((clone $reports)->where(fn ($query) => $query->whereNull('resolved_at')
            ->orWhereIn('status', SupportCaseService::ACTIVE_STATUSES))->exists()) return true;
        if (\App\Models\SupportCase::query()->where('target_type', 'moderation_appeal')
            ->whereIn('status', SupportCaseService::ACTIVE_STATUSES)
            ->whereIn('target_id', \App\Models\SupportModerationAction::query()
                ->where('listing_video_id', $row->id)->select('id'))->exists()) return true;
        $last = $reports->latest('resolved_at')->first();
        if (!$last) return false;

        return $centrallyApproved
            ? !$this->retention->mayPurge('R07', $row->actor_id, $last->resolved_at)
            : $this->retention->disposition('R07', $row->actor_id, $last->resolved_at)['status'] !== 'eligible_for_review';
    }

    private function removeStoredVideo(ListingVideo $row): void
    {
        $this->storage->clearListingIntake($row->sourcePath(), null);
        foreach (range(1, max(1, $row->attempt)) as $attempt) {
            foreach (['economy.mp4', 'standard.mp4', 'poster.jpg'] as $name) {
                $this->storage->deletePrivate($row->derivativePath($name, $attempt));
            }
        }
        $row->update(['cleaned_at'=>now(), 'session_uri'=>null]);
    }

    private function retire(ListingVideo $row): void
    {
        $row->update(['active'=>false, 'review'=>'hidden', 'retired_at'=>now()]);
        $this->events->cancelFor('video.process', 'upload_id', [$row->id]);
        $this->events->record('video.cleanup', $row->id.':retired', ['upload_id'=>$row->id], $row->work_until);
    }

    private function editable(User $actor, string $key): ListingEditorDraft
    {
        $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
        $draft = $this->drafts->owned($actor, $key, true);
        $this->drafts->assertEditable($actor, $draft->property_id ? Property::query()->findOrFail($draft->property_id) : null);
        return $draft;
    }

    private function findInDraft(ListingEditorDraft $draft, string $id, bool $lock, bool $activeOnly = true): ListingVideo
    {
        $query = ListingVideo::query()->whereKey($id)->where('actor_id', $draft->user_id)
            ->where(fn ($scope) => $scope->where('draft_id', $draft->id)
                ->when($draft->property_id, fn ($owned) => $owned->orWhere('property_id', $draft->property_id)));
        if ($activeOnly) $query->where('active', true);
        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function pendingForDraft(ListingEditorDraft $draft, bool $lock = false): ?ListingVideo
    {
        $query = ListingVideo::query()->where('draft_id', $draft->id)->where('actor_id', $draft->user_id)
            ->where('active', true)->whereNull('property_id');
        return ($lock ? $query->lockForUpdate() : $query)->first();
    }
}
