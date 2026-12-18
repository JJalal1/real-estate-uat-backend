<?php

namespace App\Services;

use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportModerationAction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ErasureCleanupRights
{
    public function __construct(private readonly PrivacyRetention $retention) {}

    public function accountHasFinancialRecord(int $userId): bool
    {
        return DB::table('property_deal_financial_terms')
            ->where(fn ($query) => $query->where('buyer_user_id', $userId)->orWhere('advertiser_user_id', $userId))->exists()
            || DB::table('rental_contracts')
                ->where(fn ($query) => $query->where('tenant_user_id', $userId)->orWhere('advertiser_user_id', $userId))->exists()
            || DB::table('property_agreements')->where('status', 'accepted')
                ->where(fn ($query) => $query->where('requester_user_id', $userId)->orWhere('advertiser_user_id', $userId))->exists();
    }

    public function accountHasOpenCase(int $userId): bool
    {
        return SupportCase::query()->whereIn('status', SupportCaseService::ACTIVE_STATUSES)
            ->where(fn ($query) => $query->where('requester_user_id', $userId)
                ->orWhereIn('report_group_id', DB::table('support_report_groups')->where('reported_user_id', $userId)->select('id')))
            ->exists();
    }

    /** Caller holds the erased account lock used by reports, appeals and hold changes. */
    public function listingIsProtected(User $owner, ?Property $property): bool
    {
        if (!$property || (int) $property->user_id !== $owner->id || $property->status !== 'archived'
            || $property->financial_hold_at || $this->retention->held('R07', $owner->id)
            || $this->retention->held('R08', $owner->id)) {
            return true;
        }

        foreach (['property_agreements', 'rental_contracts', 'property_deal_financial_terms',
            'property_sai_settlements', 'broker_deal_outcomes', 'property_platform_receivables', 'property_payments'] as $table) {
            if (DB::table($table)->where('property_id', $property->id)->exists()) return true;
        }

        $cases = SupportCase::query()->where(fn ($query) => $query->where('context_property_id', $property->id)
            ->orWhere(fn ($listing) => $listing->where('target_type', 'listing')->where('target_id', $property->id))
            ->orWhere(fn ($images) => $images->where('target_type', 'listing_image')->whereIn('target_id',
                DB::table('property_images')->where('property_id', $property->id)->select('id')))
            ->orWhereIn('listing_video_id', DB::table('listing_videos')->where('property_id', $property->id)->select('id')));
        if ((clone $cases)->where(fn ($query) => $query->whereNull('resolved_at')
            ->orWhereIn('status', SupportCaseService::ACTIVE_STATUSES))->exists()) return true;
        $last = $cases->latest('resolved_at')->first(['id', 'resolved_at']);
        if ($last && !$this->retention->mayPurge('R07', $owner->id, $last->resolved_at)) return true;

        $decisions = SupportModerationAction::query()->where('property_id', $property->id);
        if (SupportCase::query()->where('target_type', 'moderation_appeal')
            ->whereIn('target_id', (clone $decisions)->select('id'))
            ->whereIn('status', SupportCaseService::ACTIVE_STATUSES)->exists()) return true;
        $hours = filter_var(config('ugc_policy.appeal_window_hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($hours === false) return $decisions->exists();

        return $decisions->whereNull('lifted_at')->where('created_at', '>', now()->subHours($hours))->exists();
    }
}
