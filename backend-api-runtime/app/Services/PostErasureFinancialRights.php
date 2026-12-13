<?php

namespace App\Services;

use App\Models\PostErasureFinancialClaim;
use App\Models\PropertyDealFinancialTerm;
use App\Models\PropertyPayment;
use App\Models\PropertyPaymentMethod;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportTask;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Called in-process by the trusted verification adapter after it proves the former account holder. */
final class PostErasureFinancialRights
{
    public const PAYMENT = 'payment';
    public const DISPUTE = 'dispute';

    public function __construct(
        private readonly PropertyFinancialService $finance,
        private readonly SupportTaskService $tasks,
        private readonly CloudAssetStorageService $storage,
        private readonly AuditLogService $audit,
    ) {}

    public function issue(
        int $verifiedUserId,
        string $erasureReference,
        int $receivableId,
        string $verificationReference,
        string $purpose,
        CarbonInterface $validUntil,
    ): string {
        abort_unless(Str::isUuid($erasureReference), 404);
        $erasureReference = strtolower($erasureReference);
        Validator::make(['verification_reference' => $verificationReference, 'purpose' => $purpose], [
            'verification_reference' => ['required', 'regex:/\A[A-Za-z0-9._:-]{16,160}\z/'],
            'purpose' => ['required', 'in:payment,dispute'],
        ])->validate();
        abort_if($validUntil->isPast() || $validUntil->gt(now()->addMinutes(15)), 422, 'مدة التحقق غير صالحة.');

        return DB::transaction(function () use ($verifiedUserId, $erasureReference, $receivableId, $verificationReference, $purpose, $validUntil): string {
            [, $receivable] = $this->formerDebtor($verifiedUserId, $erasureReference, $receivableId);
            $claim = PostErasureFinancialClaim::query()->firstOrCreate(
                ['verification_digest' => hash('sha256', $verificationReference)],
                [
                    'erasure_receipt_id' => $erasureReference, 'receivable_id' => $receivableId,
                    'purpose' => $purpose, 'issued_at' => now(), 'expires_at' => $validUntil,
                ],
            );
            abort_unless($claim->erasure_receipt_id === $erasureReference && (int) $claim->receivable_id === $receivableId
                && $claim->purpose === $purpose && !$claim->revoked_at && $claim->expires_at->isFuture(), 409);
            if ($claim->wasRecentlyCreated) {
                $this->audit->record(null, 'finance.post_erasure_verification_recorded', $receivable,
                    ['purpose' => $purpose, 'verified_claim_id' => $claim->id], targetUserId: $verifiedUserId);
            }

            return $claim->id;
        });
    }

    public function status(string $claimId, int $verifiedUserId): array
    {
        [$claim, , $receivable] = $this->claim($claimId, $verifiedUserId);
        $result = $claim->consumed_at ? $claim : PostErasureFinancialClaim::query()
            ->where('erasure_receipt_id', $claim->erasure_receipt_id)->where('receivable_id', $claim->receivable_id)
            ->where('purpose', $claim->purpose)->whereNotNull('consumed_at')->latest('consumed_at')->latest('id')->first();
        $payment = $result?->payment_id ? PropertyPayment::query()->findOrFail($result->payment_id, ['reference', 'status']) : null;
        $dispute = $result?->dispute_id ? DB::table('property_financial_disputes')->where('id', $result->dispute_id)->first(['reference', 'status', 'resolution']) : null;
        $balance = round(max(0, $receivable->amount_total - $receivable->amount_paid), 2);

        return [
            'purpose' => $claim->purpose, 'reference' => $receivable->reference, 'currency' => $receivable->currency,
            'remaining_amount' => $balance, 'receivable_status' => $receivable->status,
            'payment' => $payment?->only(['reference', 'status']), 'dispute' => $dispute ? (array) $dispute : null,
            'payment_methods' => $claim->purpose === self::PAYMENT && !$claim->consumed_at && $balance > 0
                ? $this->finance->paymentMethods($balance, $receivable->currency, 'platform_receivable') : [],
        ];
    }

    public function submitPayment(string $claimId, int $verifiedUserId, int $methodId, float $amount, UploadedFile $proof, Request $request): array
    {
        Validator::make(['proof' => $proof, 'amount' => $amount], [
            'proof' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999999999.99'],
        ])->validate();
        $fingerprint = hash_file('sha256', $proof->getPathname());
        if ($fingerprint === false) throw new RuntimeException('Could not read the submitted payment proof.');
        $intent = hash('sha256', json_encode([$methodId, $amount, $fingerprint], JSON_THROW_ON_ERROR));
        $path = null;

        try {
            return DB::transaction(function () use ($claimId, $verifiedUserId, $methodId, $amount, $proof, $request, $intent, $fingerprint, &$path): array {
                [$claim, $debtor, $receivable] = $this->claim($claimId, $verifiedUserId, self::PAYMENT, true);
                if ($this->isReplay($claim, $intent)) {
                    return PropertyPayment::query()->findOrFail($claim->payment_id, ['reference', 'status'])->only(['reference', 'status']);
                }

                $term = PropertyDealFinancialTerm::query()->findOrFail($receivable->deal_financial_term_id);
                $method = PropertyPaymentMethod::query()->findOrFail($methodId);
                abort_unless($term->currency === $receivable->currency, 409, 'عملة المستحق لا تطابق الصفقة.');
                // Review takes the task lock before the payment lock.
                SupportTask::query()->where('source_type', 'payment_review')->whereIn('source_id', PropertyPayment::query()
                    ->where('deal_financial_term_id', $term->id)->where('payer_user_id', $debtor->id)
                    ->where('mode', 'platform_receivable')->select('id'))->orderBy('id')->lockForUpdate()->get();
                $payment = $this->finance->createPayment($term, $debtor, 'platform_receivable', $method, $request, $amount);
                $path = $this->storage->storePrivate($proof, 'financial/payment-proofs/'.$payment->id.'/'.$claim->id);
                $updated = $this->finance->submitProof($payment, $debtor, [
                    'proof_path' => $path, 'proof_original_name' => 'payment-proof',
                    'proof_mime_type' => $proof->getMimeType(), 'proof_size_bytes' => $proof->getSize(),
                    'proof_sha256' => $fingerprint,
                ], $request);
                if ($updated->proof_path === $path) {
                    $this->tasks->projectPayment($updated);
                } else {
                    $this->storage->deletePrivate($path);
                    $path = null;
                }
                $claim->forceFill(['payment_id' => $updated->id, 'intent_digest' => $intent, 'consumed_at' => now()])->save();
                $this->audit->record(null, 'finance.post_erasure_proof_received', $updated,
                    ['receivable_id' => $receivable->id, 'verified_claim_id' => $claim->id], $request, $debtor->id);

                return $updated->only(['reference', 'status']);
            });
        } catch (Throwable $error) {
            if ($path !== null) $this->storage->deletePrivate($path);

            throw $error;
        }
    }

    public function openDispute(string $claimId, int $verifiedUserId, string $reason): array
    {
        $reason = trim($reason);
        Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'min:3', 'max:1000']])->validate();
        $intent = hash('sha256', $reason);

        return DB::transaction(function () use ($claimId, $verifiedUserId, $reason, $intent): array {
            [$claim, $debtor, $receivable] = $this->claim($claimId, $verifiedUserId, self::DISPUTE, true);
            $disputes = DB::table('property_financial_disputes');
            if (!$this->isReplay($claim, $intent)) {
                PropertyDealFinancialTerm::query()->whereKey($receivable->deal_financial_term_id)->lockForUpdate()->firstOrFail();
                $receivable = PropertyPlatformReceivable::query()->lockForUpdate()->findOrFail($receivable->id);
                $open = (clone $disputes)->where('status', 'open')->whereIn('id', PostErasureFinancialClaim::query()
                    ->where('receivable_id', $receivable->id)->select('dispute_id'))->first(['id', 'reason']);
                abort_if($open && $open->reason !== $reason, 409, 'يوجد اعتراض مفتوح لهذا المستحق.');
                $disputeId = $open?->id ?? $disputes->insertGetId([
                    'reference' => 'DSP-'.Str::upper(Str::random(24)), 'deal_financial_term_id' => $receivable->deal_financial_term_id,
                    'opened_by_user_id' => $debtor->id, 'status' => 'open', 'reason' => $reason,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($receivable->status !== 'paid') $receivable->forceFill(['status' => 'disputed'])->save();
                $claim->forceFill(['dispute_id' => $disputeId, 'intent_digest' => $intent, 'consumed_at' => now()])->save();
                $this->audit->record(null, 'finance.post_erasure_dispute_received', $receivable,
                    ['dispute_id' => $disputeId, 'verified_claim_id' => $claim->id], targetUserId: $debtor->id);
            }

            return (array) $disputes->where('id', $claim->dispute_id)->first(['reference', 'status']);
        }, 3);
    }

    public function resolveDispute(int $disputeId, User $reviewer, string $decision, string $resolution, Request $request): array
    {
        abort_unless($reviewer->account_status === User::STATUS_ACTIVE && $reviewer->hasPermission('finance.manage'), 403);
        $resolution = trim($resolution);
        Validator::make(compact('decision', 'resolution'), [
            'decision' => ['required', 'in:resolved,dismissed'], 'resolution' => ['required', 'string', 'min:3', 'max:1000'],
        ])->validate();

        return DB::transaction(function () use ($disputeId, $reviewer, $decision, $resolution, $request): array {
            $claim = PostErasureFinancialClaim::query()->where('dispute_id', $disputeId)->firstOrFail();
            $receivable = PropertyPlatformReceivable::query()->findOrFail($claim->receivable_id);
            PropertyDealFinancialTerm::query()->whereKey($receivable->deal_financial_term_id)->lockForUpdate()->firstOrFail();
            $receivable = PropertyPlatformReceivable::query()->lockForUpdate()->findOrFail($receivable->id);
            $disputes = DB::table('property_financial_disputes');
            $dispute = (clone $disputes)->where('id', $disputeId)->lockForUpdate()->first();
            abort_unless($dispute && (int) $dispute->deal_financial_term_id === (int) $receivable->deal_financial_term_id, 404);
            abort_if((int) $dispute->opened_by_user_id === (int) $reviewer->id, 403);
            if ($dispute->status !== 'open') {
                abort_unless($dispute->status === $decision && $dispute->resolution === $resolution, 409);

                return ['reference' => $dispute->reference, 'status' => $dispute->status];
            }

            (clone $disputes)->where('id', $disputeId)->update([
                'status' => $decision, 'resolution' => $resolution, 'resolved_by_user_id' => $reviewer->id,
                'resolved_at' => now(), 'updated_at' => now(),
            ]);
            if ($receivable->status === 'disputed' && !(clone $disputes)->where('deal_financial_term_id', $receivable->deal_financial_term_id)
                ->where('status', 'open')->exists()) {
                $receivable->forceFill(['status' => $receivable->due_at?->isPast() ? 'overdue' : 'open'])->save();
            }
            $this->audit->record($reviewer, 'finance.post_erasure_dispute_resolved', $receivable,
                ['dispute_id' => $disputeId, 'decision' => $decision], $request, (int) $dispute->opened_by_user_id);

            return ['reference' => $dispute->reference, 'status' => $decision];
        }, 3);
    }

    public function revoke(string $claimId, int $verifiedUserId): void
    {
        DB::transaction(function () use ($claimId, $verifiedUserId): void {
            [$claim, , $receivable] = $this->claim($claimId, $verifiedUserId, lock: true);
            $claim->forceFill(['revoked_at' => now()])->save();
            $this->audit->record(null, 'finance.post_erasure_verification_revoked', $receivable,
                ['verified_claim_id' => $claim->id], targetUserId: $verifiedUserId);
        });
    }

    private function claim(string $claimId, int $verifiedUserId, ?string $purpose = null, bool $lock = false): array
    {
        abort_unless(Str::isUuid($claimId), 404);
        $query = PostErasureFinancialClaim::query();
        if ($lock) $query->lockForUpdate();
        $claim = $query->findOrFail(strtolower($claimId));
        [$user, $due] = $this->formerDebtor($verifiedUserId, $claim->erasure_receipt_id, (int) $claim->receivable_id);
        abort_if($purpose !== null && $claim->purpose !== $purpose, 404);
        abort_if($claim->revoked_at || !$claim->expires_at->isFuture(), 410, 'انتهت صلاحية التحقق.');

        return [$claim, $user, $due];
    }

    private function formerDebtor(int $verifiedUserId, string $erasureReference, int $receivableId): array
    {
        abort_unless(DB::table('account_erasure_receipts')->where('id', $erasureReference)->where('user_id', $verifiedUserId)->exists(), 404);
        $user = User::query()->where('account_status', User::STATUS_DELETED)->find($verifiedUserId);
        $receivable = PropertyPlatformReceivable::query()->owedBy($verifiedUserId)->find($receivableId);
        abort_unless($user && $receivable, 404);

        return [$user, $receivable];
    }

    private function isReplay(PostErasureFinancialClaim $claim, string $intent): bool
    {
        if (!$claim->consumed_at) return false;
        abort_unless(hash_equals((string) $claim->intent_digest, $intent), 409, 'استُخدم التحقق لعملية أخرى.');

        return true;
    }
}
