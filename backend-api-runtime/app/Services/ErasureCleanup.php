<?php

namespace App\Services;

use App\Models\ListingDocument;
use App\Models\ListingEditorDraft;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ErasureCleanup
{
    private const TABLE = 'privacy_erasure_cleanup_work';

    private const RESOURCES = [
        'drafts' => 'R04',
        'uploads' => 'R04',
        'draft_videos' => 'R04',
        'images' => 'R05',
        'videos' => 'R05',
        'professional_photo' => 'R05',
        'verification' => 'R06',
        'listing_proofs' => 'R06',
        'support_attachments' => 'R07',
        'unreported_ai' => 'R11',
    ];

    private const PER_WORK = 4;

    public function __construct(
        private readonly PrivacyRetention $retention,
        private readonly ErasureCleanupRights $rights,
        private readonly CloudAssetStorageService $storage,
        private readonly ListingImageService $images,
    ) {}

    /** Keep the protected path outside the user profile and public discovery. */
    public function recordHeldProfessionalPhoto(string $receipt, string $path): void
    {
        DB::table(self::TABLE)->insertOrIgnore([
            'receipt_id' => $receipt, 'resource' => 'professional_photo', 'protected_asset_path' => $path,
            'next_run_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function run(int $limit): array
    {
        $limit = max(1, min(250, $limit));
        $counts = ['inspected' => 0, 'purged' => 0, 'failed' => 0];
        $resources = array_filter(self::RESOURCES, fn (string $category): bool => $this->retention->permitsCleanup($category));
        if (!$resources) return $counts;
        foreach ($resources as $resource => $category) {
            if ($resource !== 'professional_photo') $this->admit($resource, $limit);
        }

        $ids = DB::table(self::TABLE)->whereIn('resource', array_keys($resources))->whereNull('completed_at')
            ->where('next_run_at', '<=', now())->orderBy('next_run_at')->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $counts['inspected']++;
            try {
                for ($i = 0; $i < self::PER_WORK; $i++) {
                    [$purged, $more] = $this->process((int) $id);
                    $counts['purged'] += $purged;
                    if (!$more) break;
                }
            } catch (Throwable $error) {
                $counts['failed']++;
                DB::table(self::TABLE)->where('id', $id)->whereNull('completed_at')->where('next_run_at', '<=', now())
                    ->update(['status' => 'retry', 'failure_count' => DB::raw('failure_count + 1'),
                        'next_run_at' => now()->addMinutes(15), 'updated_at' => now()]);
                Log::warning('privacy.erasure_cleanup_retry', ['work_id' => $id, 'exception' => $error::class]);
            }
        }

        return $counts;
    }

    private function admit(string $resource, int $limit): void
    {
        $ids = DB::table('account_erasure_receipts as erasure')->join('users', 'users.id', '=', 'erasure.user_id')
            ->where('users.account_status', User::STATUS_DELETED)
            ->whereNotExists(fn ($query) => $query->from(self::TABLE.' as work')->selectRaw('1')
                ->whereColumn('work.receipt_id', 'erasure.id')->where('work.resource', $resource))
            ->orderBy('erasure.erased_at')->orderBy('erasure.id')->limit($limit)->pluck('erasure.id');
        if ($ids->isEmpty()) return;

        $now = now();
        DB::table(self::TABLE)->insertOrIgnore($ids->map(fn (string $receipt): array => [
            'receipt_id' => $receipt, 'resource' => $resource, 'next_run_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ])->all());
    }

    private function process(int $id): array
    {
        return DB::transaction(function () use ($id): array {
            $work = DB::table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
            if (!$work || $work->completed_at || Carbon::parse($work->next_run_at)->isFuture()) return [0, false];

            $category = self::RESOURCES[$work->resource] ?? null;
            $receipt = DB::table('account_erasure_receipts')->where('id', $work->receipt_id)->first();
            if (!$category || !$receipt) return [0, false];
            $owner = User::query()->lockForUpdate()->findOrFail($receipt->user_id);
            if ($owner->account_status !== User::STATUS_DELETED
                || !$this->retention->mayPurge($category, $owner->id, Carbon::parse($receipt->erased_at))
                || $this->otherHold($work->resource, $owner->id)) {
                $this->checkpoint($work, null, false, false, 0, 'deferred');

                return [0, false];
            }

            if ($work->resource === 'verification') {
                if ($this->rights->accountHasFinancialRecord($owner->id) || $this->rights->accountHasOpenCase($owner->id)) {
                    $this->checkpoint($work, null, false, false, 0, 'deferred');

                    return [0, false];
                }
                $removed = app(AccountErasureService::class)->purgeVerificationDocuments($owner);
                $this->checkpoint($work, null, false, true, $removed, 'completed');

                return [$removed, false];
            }

            if ($work->resource === 'professional_photo') {
                return [$this->purgeProfessionalPhoto($work, $owner), false];
            }

            $candidate = $this->candidates($work->resource, $owner->id)->orderBy('id');
            if ($work->cursor !== null) $candidate->where('id', '>', $work->cursor);
            $rows = $candidate->limit(2)->lockForUpdate()->get();
            $row = $rows->first();
            $purged = $row && $this->purgeRow($work->resource, $owner, $row) ? 1 : 0;
            $blocked = (bool) $work->scan_blocked || ($row && !$purged);
            $more = $rows->count() > 1;
            $cursor = $more ? (string) $row->id : null;
            $status = $more ? 'pending' : ($blocked ? 'deferred' : 'completed');
            $this->checkpoint($work, $cursor, $more && $blocked, $status === 'completed', $purged, $status);

            return [$purged, $more];
        });
    }

    private function otherHold(string $resource, int $userId): bool
    {
        return match ($resource) {
            'verification' => $this->retention->held('R03', $userId) || $this->retention->held('R08', $userId),
            'drafts' => $this->retention->held('R06', $userId),
            'support_attachments' => $this->retention->held('R08', $userId),
            'professional_photo' => $this->retention->held('R07', $userId),
            default => false,
        };
    }

    private function purgeProfessionalPhoto(object $work, User $owner): int
    {
        $path = (string) $work->protected_asset_path;
        $knownPath = $this->under($path, 'professional-display/v1/'.$owner->id.'/')
            || $this->under($path, 'professional-photos/'.$owner->id.'/');
        if ($this->rights->accountHasOpenCase($owner->id) || !$knownPath) {
            $this->checkpoint($work, null, false, false, 0, 'deferred');

            return 0;
        }
        if (!User::query()->where('public_professional_photo_path', $path)->exists()
            && !DB::table(self::TABLE)->where('id', '<>', $work->id)->where('protected_asset_path', $path)->exists()) {
            app(ProfessionalPhotoService::class)->remove($path);
        }
        DB::table(self::TABLE)->where('id', $work->id)->update(['protected_asset_path' => null]);
        $this->checkpoint($work, null, false, true, 1, 'completed');

        return 1;
    }

    private function candidates(string $resource, int $userId): Builder
    {
        $properties = DB::table('properties')->where('user_id', $userId)->where('status', 'archived')->select('id');

        return match ($resource) {
            'drafts' => DB::table('listing_editor_drafts')->where('user_id', $userId),
            'uploads' => DB::table('listing_media_uploads')->where('actor_id', $userId),
            'draft_videos', 'videos' => DB::table('listing_videos')->where('actor_id', $userId)->whereNull('cleaned_at')
                ->when($resource === 'videos', fn ($query) => $query->whereNotNull('property_id'), fn ($query) => $query->whereNull('property_id')),
            'images' => DB::table('property_images')->whereIn('property_id', $properties),
            'listing_proofs' => DB::table('listing_documents')->whereIn('property_id', $properties)
                ->where(fn ($query) => $query->whereNull('uploaded_by_user_id')->orWhere('uploaded_by_user_id', $userId)),
            'support_attachments' => DB::table('support_case_files')->whereIn('support_case_message_id',
                DB::table('support_case_messages')->select('id')->where('actor_user_id', $userId)->where('actor_role', 'requester')
                    ->whereIn('support_case_id', DB::table('support_cases')->select('id')
                        ->where('requester_user_id', $userId)->where('kind', 'support_ticket')
                        ->whereNull('target_type')->whereNull('context_property_id')->whereNull('source_thread_id'))),
            'unreported_ai' => DB::table('ai_answer_receipts')->where('user_id', $userId)->whereNull('support_case_id'),
        };
    }

    private function purgeRow(string $resource, User $owner, object $row): bool
    {
        return match ($resource) {
            'drafts' => $this->purgeDraft($owner, (int) $row->id),
            'uploads' => app(ListingMediaIntake::class)->purgeErased((string) $row->id, $owner),
            'draft_videos', 'videos' => app(ListingVideoIntake::class)->purgeErased((string) $row->id, $owner),
            'images', 'listing_proofs' => $this->purgeListingFile($resource, $owner, $row),
            'support_attachments' => $this->purgeSupportFile($owner, $row),
            'unreported_ai' => DB::table('ai_answer_receipts')->where('id', $row->id)->whereNull('support_case_id')->delete() === 1,
        };
    }

    private function purgeDraft(User $owner, int $id): bool
    {
        $draft = ListingEditorDraft::query()->where('user_id', $owner->id)->findOrFail($id);
        $paths = $draft->images ?? [];
        foreach ($paths as $path) {
            if (!is_string($path) || !$this->under($path, 'editor-drafts/'.$owner->id.'/')) return false;
        }
        if (($draft->payload['draft_kind'] ?? null) === 'retired') {
            if (!empty($draft->payload['cleanup_documents']) && ($this->rights->accountHasFinancialRecord($owner->id)
                || $this->rights->accountHasOpenCase($owner->id))) return false;
            app(ListingEditorDraftService::class)->cleanRetiredMedia($draft);
        }
        $draft->delete();
        foreach (array_unique($paths) as $path) $this->images->removeIfUnused($path, true);

        return true;
    }

    private function purgeListingFile(string $resource, User $owner, object $row): bool
    {
        $property = Property::withoutGlobalScopes()->lockForUpdate()->find($row->property_id);
        if ($this->rights->listingIsProtected($owner, $property)) return false;

        if ($resource === 'images') {
            if (!$this->under($row->path, 'listing-originals/'.$property->id.'/')
                && !$this->under($row->path, 'editor-drafts/'.$owner->id.'/')
                && !$this->under($row->path, 'properties/')) return false;
            PropertyImage::query()->whereKey($row->id)->delete();
            $this->images->removeIfUnused($row->path, true);

            return true;
        }

        if (!$this->under($row->path, 'listing_proofs/'.$property->id.'/')) return false;
        ListingDocument::query()->whereKey($row->id)->delete();
        if (!ListingDocument::query()->where('path', $row->path)->exists()) $this->storage->deletePrivate($row->path);

        return true;
    }

    private function purgeSupportFile(User $owner, object $file): bool
    {
        $caseId = DB::table('support_case_messages')->where('id', $file->support_case_message_id)->value('support_case_id');
        $case = SupportCase::query()->lockForUpdate()->find($caseId);
        if (!$case || in_array($case->status, SupportCaseService::ACTIVE_STATUSES, true)
            || !$this->retention->mayPurge('R07', $owner->id, $case->resolved_at)
            || !$this->under($file->private_path, 'support-evidence/')) return false;
        DB::table('support_case_files')->where('id', $file->id)->delete();
        if (!DB::table('support_case_files')->where('private_path', $file->private_path)->exists()) {
            $this->storage->deletePrivate($file->private_path);
        }

        return true;
    }

    private function under(string $path, string $prefix): bool
    {
        return str_starts_with($path, $prefix) && strlen($path) > strlen($prefix)
            && preg_match('#^[A-Za-z0-9._/-]+$#D', $path) === 1
            && !in_array('..', explode('/', $path), true);
    }

    private function checkpoint(object $work, ?string $cursor, bool $blocked, bool $completed, int $purged, string $status): void
    {
        DB::table(self::TABLE)->where('id', $work->id)->update([
            'status' => $status, 'cursor' => $cursor, 'scan_blocked' => $blocked,
            'purged_count' => (int) $work->purged_count + $purged,
            'approval_reference' => trim((string) config('privacy_retention.approval_reference')),
            'next_run_at' => $status === 'deferred' ? now()->addHour() : now(),
            'completed_at' => $completed ? now() : null, 'updated_at' => now(),
        ]);
    }
}
