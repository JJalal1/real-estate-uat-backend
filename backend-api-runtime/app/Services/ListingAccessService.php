<?php

namespace App\Services;

use App\Models\Property;
use App\Models\User;
use App\Services\ContentModeration\CapabilityRestriction;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

class ListingAccessService
{
    public function isProfessional(User $user): bool
    {
        return $user->hasMarketplaceProfessionalProfile();
    }

    public function metadata(User $user): array
    {
        $personal = ! $this->isProfessional($user);
        $count = Property::withoutGlobalScopes()->where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNotNull('first_listed_at')->orWhereNotNull('published_at')
                ->orWhereNotNull('submitted_at'))->count();

        return [
            'contact_phone_policy' => app(ListingContactService::class)->policy(),
            'mode' => $personal ? 'personal' : 'professional',
            'listing_limit' => $personal ? 1 : null,
            'listing_count' => $count,
            'can_create' => $user->canCreateListings(),
            'upgrade_required' => $personal && ($user->first_marketplace_listing_id !== null || $count > 0),
        ];
    }

    /** Called with the account locked in the same transaction as submission. */
    public function authorizePublication(User $user, Property $listing, Request $request): void
    {
        app(CapabilityRestriction::class)->assertAllowed($user, 'publication');
        abort_if($user->support_publication_hold_case_id !== null, 403, 'النشر موقوف مؤقتًا. راجع الدعم.');
        abort_unless($user->canManageExistingListings(), 403);
        abort_if($listing->first_listed_at === null && $listing->published_at === null && $user->hasPublicationRestriction(),
            403, 'نشر إعلانات جديدة متوقف. راجع سبب الإيقاف في الإشعارات.');
        abort_if($listing->moderationActions()->where('scope', 'listing')->effective()->exists(), 403,
            'الإعلان موقوف بقرار من الدعم. راجع سبب الإيقاف في الإشعارات.');
        if ($this->isProfessional($user)) return;

        // Resubmitting or editing a historical listing never consumes another listing.
        if ($listing->first_listed_at !== null || $listing->published_at !== null || $listing->submitted_at !== null) return;
        $firstId = $user->first_marketplace_listing_id ?? Property::withoutGlobalScopes()
            ->where('user_id', $user->id)->where(fn ($query) => $query->whereNotNull('first_listed_at')
                ->orWhereNotNull('published_at')->orWhereNotNull('submitted_at'))->min('id');
        if ($firstId === null || (int) $firstId === (int) $listing->id) {
            if ($user->first_marketplace_listing_id === null) {
                $user->forceFill(['first_marketplace_listing_id' => $listing->id])->save();
            }
            return;
        }
        if (! $request->boolean('upgrade_to_broker')) {
            throw new HttpResponseException(response()->json([
                'code' => 'broker_upgrade_required',
                'upgrade_required' => true,
                'message' => 'رقِّ حسابك إلى دلال لنشر إعلانك الثاني وإدارة عقاراتك ومتابعة عملائك.',
            ], 409));
        }

        $user->forceFill([
            'account_type' => User::ACCOUNT_TYPE_BROKER,
            'first_marketplace_listing_id' => $firstId,
            'broker_enrolled_at' => now(),
        ])->save();
        app(AuditLogService::class)->record($user, 'account.broker_enrolled', $user,
            ['listing_id' => $listing->id], $request, $user->id);
    }
}
