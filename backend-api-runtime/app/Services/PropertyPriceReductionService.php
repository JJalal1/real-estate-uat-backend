<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

/** One server quote/confirmation contract for web, Android and iOS. */
class PropertyPriceReductionService
{
    public const PREVIEW_SECONDS = 600;
    public const AMOUNT_RULES = ['required', 'numeric', 'gt:0', 'max:9999999999999.99', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/D'];

    public function __construct(private readonly PropertySaiService $sai, private readonly AuditLogService $audit) {}

    public function assertOwnerScope(User $actor, Property $property): void
    {
        if ((int) $property->user_id !== (int) $actor->id) $this->reject('PRICE_REDUCTION_FORBIDDEN', 403);
    }

    public function unavailableReason(Property $property, User $actor): ?string
    {
        if ((int) $property->user_id !== (int) $actor->id || !$actor->canManageExistingListings()
            || $actor->support_publication_hold_case_id !== null) return 'PRICE_REDUCTION_FORBIDDEN';
        if ($property->review_status !== 'approved' || !$property->isPubliclyAvailable()) return 'LISTING_NOT_REDUCIBLE';
        $term = $property->currentSaiTerm;
        if (!$term) return 'SAI_TERMS_MISSING';
        if (!$this->validTerm($property, $term)) return 'SAI_TERMS_INVALID';
        return $this->sai->listingBasis($property) > 0 ? null : 'LISTING_NOT_REDUCIBLE';
    }

    public function preview(User $actor, Property $property, string|int|float $amount): array
    {
        // Keep the same lock ordering as the existing advertiser/term workflows.
        return DB::transaction(function () use ($actor, $property, $amount): array {
            $owner = User::query()->lockForUpdate()->findOrFail($actor->id);
            $listing = Property::query()->lockForUpdate()->findOrFail($property->id);
            $this->assertEligible($listing, $owner);
            $term = $listing->currentSaiTerm;
            $current = $this->money($this->sai->listingBasis($listing));
            $next = $this->money($amount);
            $this->assertReduction($listing, $term, (float) $current, (float) $next);
            $id = (string) Str::uuid();
            $expiry = now()->addSeconds(self::PREVIEW_SECONDS);
            $basis = [
                'version' => 1, 'operation_id' => $id, 'actor_id' => (int) $owner->id,
                'property_id' => (int) $listing->id, 'current_price' => $current,
                'new_price' => $next, 'state' => $this->state($listing, $term),
                'expires_at' => $expiry->timestamp,
            ];
            return [
                'preview_id' => Crypt::encryptString(json_encode($basis, JSON_THROW_ON_ERROR)),
                'operation_id' => $id, 'expires_at' => $expiry->toIso8601String(),
                'property_id' => (int) $listing->id, 'purpose' => $listing->purpose,
                'currency' => $listing->currency, 'current_price' => (float) $current,
                'new_price' => (float) $next, 'sai_term_id' => (int) $term->id,
                'before' => $this->sai->completedDealCharges($term, (float) $current),
                'after' => $this->sai->completedDealCharges($term, (float) $next),
            ];
        }, 3);
    }

    /** Saved receipt and locked property; the controller serializes through the existing detail contract. */
    public function confirm(User $actor, Property $property, string $preview, Request $request): array
    {
        $basis = $this->decode($preview);
        if ($basis['actor_id'] !== (int) $actor->id || $basis['property_id'] !== (int) $property->id) {
            $this->reject('PRICE_REDUCTION_FORBIDDEN', 403);
        }
        return DB::transaction(function () use ($actor, $property, $basis, $request): array {
            $owner = User::query()->lockForUpdate()->findOrFail($actor->id);
            $listing = Property::query()->lockForUpdate()->findOrFail($property->id);
            if ((int) $listing->user_id !== (int) $owner->id || !$owner->canManageExistingListings()
                || $owner->support_publication_hold_case_id !== null) $this->reject('PRICE_REDUCTION_FORBIDDEN', 403);

            // The listing lock serializes both devices. The immutable log is the durable receipt,
            // including after a lost HTTP response or an expired but already-applied preview.
            $receipt = AuditLog::query()->where('actor_user_id', $owner->id)
                ->where('subject_type', 'Property')->where('subject_id', $listing->id)
                ->where('action', Property::PRICE_REDUCED)
                ->where('metadata->operation_id', $basis['operation_id'])->first();
            if ($receipt) {
                return ['saved' => true, 'operation_id' => $basis['operation_id'], 'replayed' => true,
                    'applied_price' => (float) $receipt->metadata['new_price'], 'property' => $listing];
            }
            if ($basis['expires_at'] <= now()->timestamp) $this->reject('PRICE_PREVIEW_EXPIRED', 410);
            $this->assertEligible($listing, $owner);
            $term = $listing->currentSaiTerm;
            if (!hash_equals($basis['state'], $this->state($listing, $term))
                || $basis['current_price'] !== $this->money($this->sai->listingBasis($listing))) {
                $this->reject('PRICE_PREVIEW_STALE', 409);
            }
            $current = (float) $basis['current_price']; $next = (float) $basis['new_price'];
            $this->assertReduction($listing, $term, $current, $next);
            $metadata = [
                'operation_id' => $basis['operation_id'], 'current_price' => $current,
                'new_price' => $next, 'purpose' => $listing->purpose, 'currency' => $listing->currency,
                'price_display_mode' => $listing->price_display_mode, 'sai_term_id' => (int) $term->id,
                'before' => $this->sai->completedDealCharges($term, $current),
                'after' => $this->sai->completedDealCharges($term, $next),
            ];
            $listing->recordingPriceReduction = true;
            try {
                $listing->price = $next;
                if ($listing->purpose === 'rent') {
                    $listing->monthly_rent = $next;
                    if ((int) $listing->listing_input_version < 6) {
                        $listing->price = round($next * max(1, (int) $listing->advance_months), 2);
                    }
                }
                $listing->save();
                $this->audit->record($owner, Property::PRICE_REDUCED, $listing, $metadata, $request, $owner->id);
            } finally {
                $listing->recordingPriceReduction = false;
            }
            // No terms, conversation snapshots, settlements or platform receivables are written.
            return ['saved' => true, 'operation_id' => $basis['operation_id'], 'replayed' => false,
                'applied_price' => $next, 'property' => $listing->fresh()];
        }, 3);
    }

    private function state(Property $property, PropertySaiTerm $term): string
    {
        $fields = array_merge(Property::PRICE_FIELDS, ['advance_months', 'rental_term_months',
            'listing_input_version', 'sai_policy_version', 'current_sai_term_id', 'user_id',
            'status', 'review_status', 'availability_status', 'financial_hold_at', 'financial_hold_reason']);
        // Views and media bookkeeping may touch updated_at without changing the
        // quoted price. PRICE_EDITED/REDUCED log IDs still fence an ABA price edit.
        return hash('sha256', json_encode([
            $property->only($fields), $term->getAttributes(),
            $property->latestPriceEvent?->id,
        ], JSON_THROW_ON_ERROR));
    }

    private function validTerm(Property $property, PropertySaiTerm $term): bool
    {
        return (int) $term->property_id === (int) $property->id && $term->purpose === $property->purpose
            && in_array($property->purpose, ['sale', 'rent'], true)
            && ($term->selection_currency === null || $term->selection_currency === $property->currency)
            && ($term->fixed_sai_currency === null || $term->fixed_sai_currency === $property->currency);
    }

    private function assertEligible(Property $property, User $owner): void
    {
        if ($reason = $this->unavailableReason($property, $owner)) {
            $this->reject($reason, $reason === 'PRICE_REDUCTION_FORBIDDEN' ? 403 : 409);
        }
    }

    private function assertReduction(Property $listing, PropertySaiTerm $term, float $current, float $next): void
    {
        if ($current <= 0 || $next <= 0 || $next >= $current) {
            throw ValidationException::withMessages(['new_price' => ['أدخل مبلغًا موجبًا أقل من السعر الحالي.']]);
        }
        if ($term->sai_amount_type === 'fixed'
            && (float) $term->fixed_sai_amount > $this->sai->maximumFixedAmount($listing->purpose, $next)) {
            throw ValidationException::withMessages(['new_price' => ['السعي الثابت يتجاوز الحد عند هذا السعر. عدّل الإعلان والسعي عبر المراجعة.']]);
        }
    }

    private function decode(string $preview): array
    {
        try {
            $basis = json_decode(Crypt::decryptString($preview), true, 16, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException $e) {
            $this->reject('PRICE_PREVIEW_INVALID', 422);
        }
        if (!is_array($basis) || ($basis['version'] ?? null) !== 1
            || !is_int($basis['actor_id'] ?? null) || !is_int($basis['property_id'] ?? null)
            || !is_int($basis['expires_at'] ?? null) || !is_string($basis['operation_id'] ?? null)
            || !Str::isUuid($basis['operation_id'])
            || !is_string($basis['state'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $basis['state'])
            || !is_string($basis['current_price'] ?? null) || !is_string($basis['new_price'] ?? null)) {
            $this->reject('PRICE_PREVIEW_INVALID', 422);
        }
        return $basis;
    }

    private function money(string|int|float $value): string
    {
        return number_format(round((float) $value, 2), 2, '.', '');
    }

    private function reject(string $code, int $status): never
    {
        $messages = [
            'PRICE_REDUCTION_FORBIDDEN' => 'لا تملك صلاحية تخفيض سعر هذا الإعلان.',
            'LISTING_NOT_REDUCIBLE' => 'التخفيض متاح للإعلان المنشور والمعتمد والمتاح.',
            'SAI_TERMS_MISSING' => 'لا توجد شروط سعي محفوظة. أكمل السعي عبر تحرير الإعلان والمراجعة.',
            'SAI_TERMS_INVALID' => 'شروط السعي المحفوظة لا تطابق الإعلان. راجع إعداد السعي.',
            'PRICE_PREVIEW_STALE' => 'تغيّر السعر أو السعي. حدّث المعاينة قبل الحفظ.',
            'PRICE_PREVIEW_EXPIRED' => 'انتهت صلاحية المعاينة. اطلب معاينة جديدة.',
            'PRICE_PREVIEW_INVALID' => 'تعذّر التحقق من معرّف المعاينة.',
        ];
        throw new HttpResponseException(response()->json(['message' => $messages[$code], 'code' => $code], $status)
            ->header('Cache-Control', 'private, no-store'));
    }
}
