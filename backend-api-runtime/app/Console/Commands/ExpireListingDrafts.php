<?php

namespace App\Console\Commands;

use App\Models\ListingEditorDraft;
use App\Models\Property;
use App\Models\User;
use App\Services\ListingEditorDraftService;
use App\Services\PrivacyRetention;
use App\Services\PropertyIdentityService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ExpireListingDrafts extends Command
{
    protected $signature = 'listings:expire-drafts';
    protected $description = 'Remove expired private drafts and release their unshared media.';

    public function handle(ListingEditorDraftService $drafts, PropertyIdentityService $identity, PrivacyRetention $retention): int
    {
        $cutoff = now()->subDays(7);
        $erased = User::query()->where('account_status', User::STATUS_DELETED)->select('id');
        // Only properties that have never been submitted carry an expiry.
        Property::withoutGlobalScope('unexpired_drafts')->where('draft_expires_at', '<=', now())
            ->whereNotIn('user_id', clone $erased)
            ->select('id', 'user_id')->chunkById(100, function ($properties) use ($drafts, $identity, $retention): void {
                foreach ($properties as $candidate) {
                    DB::transaction(function () use ($candidate, $drafts, $identity, $retention): void {
                        $actor = User::query()->lockForUpdate()->find($candidate->user_id);
                        if (!$actor || $actor->account_status === User::STATUS_DELETED
                            || $retention->held('R04', $actor->id) || $retention->held('R06', $actor->id)) return;
                        $property = Property::withoutGlobalScope('unexpired_drafts')->where('draft_expires_at', '<=', now())
                            ->whereKey($candidate->id)->lockForUpdate()->first();
                        if (!$property) return;
                        if ($property->status !== 'draft' || $property->review_status !== 'draft' || $property->first_listed_at
                            || $property->published_at || $property->submitted_at || $property->reviewed_at || $property->reviews()->exists()) {
                            $property->forceFill(['draft_expires_at'=>null])->save();
                            return;
                        }

                        $attached = ListingEditorDraft::where('property_id', $property->id)->lockForUpdate()->get();
                        $journal = $attached->shift() ?? new ListingEditorDraft([
                            'user_id'=>$actor->id, 'client_key'=>(string)Str::uuid(), 'images'=>[], 'revision'=>0, 'payload'=>[],
                        ]);
                        $drafts->retire($journal, $property->images()->pluck('path')->filter()->all(),
                            $property->documents()->pluck('path')->filter()->all());
                        foreach ($attached as $draft) $drafts->retire($draft);
                        $identity->releaseRepresentationForListing($property, 'draft_expired');
                        app(\App\Services\ListingVideoIntake::class)->retireProperty($property);
                        $property->delete();
                    });
                }
            });

        ListingEditorDraft::query()->where('created_at', '<=', $cutoff)
            ->whereNotIn('user_id', clone $erased)
            ->where(fn ($q) => $q->whereNull('payload->draft_kind')->orWhere('payload->draft_kind', '!=', 'retired'))
            ->select('id', 'user_id')->chunkById(100, function ($rows) use ($drafts, $retention): void {
                foreach ($rows as $candidate) {
                    DB::transaction(function () use ($candidate, $drafts, $retention): void {
                        $actor = User::query()->lockForUpdate()->find($candidate->user_id);
                        if (!$actor || $actor->account_status === User::STATUS_DELETED
                            || $retention->held('R04', $actor->id) || $retention->held('R06', $actor->id)) return;
                        $draft = ListingEditorDraft::query()->lockForUpdate()->find($candidate->id);
                        if ($draft && ($draft->payload['draft_kind'] ?? null) !== 'retired') $drafts->retire($draft);
                    });
                }
            });

        $failed = false;
        ListingEditorDraft::where('payload->draft_kind', 'retired')
            ->whereNotIn('user_id', $erased)
            ->where(fn ($q) => $q->whereNotNull('payload->cleanup_paths')->orWhereNotNull('payload->cleanup_documents'))
            ->chunkById(100, function ($rows) use ($drafts, &$failed): void {
                foreach ($rows as $row) {
                    try {
                        DB::transaction(function () use ($drafts, $row): void {
                            $actor = User::query()->lockForUpdate()->find($row->user_id);
                            if (!$actor || $actor->account_status === User::STATUS_DELETED) return;
                            $draft = ListingEditorDraft::query()->lockForUpdate()->find($row->id);
                            if ($draft) $drafts->cleanRetiredMedia($draft);
                        });
                    } catch (\Throwable $error) {
                        report($error);
                        $failed = true;
                    }
                }
            });
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
