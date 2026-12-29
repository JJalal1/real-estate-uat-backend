<?php

namespace App\Services;

use App\Models\AccountVerificationProfile;
use App\Models\Property;
use App\Models\PropertySaiTerm;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class PropertySaiService
{
    public const SALE_CURRENCIES = ['YER', 'YER_NEW', 'SAR', 'USD'];
    public const ZERO_FALLBACK_RATE = 0.5;
    private const SALE_CHOICES = [0, 1, 2, 3, 4, 5];
    private const RENT_CHOICES = [0, 5, 10, 20, 25, 50, 75, 100];
    public const OWNER_SALE_RATE = 1.0;
    public const OWNER_RENT_RATE = 20.0;
    public const BROKER_SALE_MAX = 5.0;
    public const BROKER_RENT_MAX = 100.0;
    public const MAX_FIXED_AMOUNT = 999999999999.99;
    public const PLATFORM_BROKER_SHARE = 10.0;
    private const PREVIOUS_PLATFORM_SHARE = 20.0;
    public const BROKER_NET_SHARE = 100.0 - self::PLATFORM_BROKER_SHARE;

    public function __construct(private readonly AuditLogService $audit) {}

    public function configure(
        User $actor,
        Property $property,
        string $payer,
        ?float $brokerRate,
        ?string $platformTermsDecision,
        Request $request,
        bool $deferPlatformTerms = false,
        string $amountType = 'percentage',
        ?float $fixedAmount = null,
    ): PropertySaiTerm {
        if ((int) $property->user_id !== (int) $actor->id) {
            abort(403, 'Only the listing advertiser can configure sai terms.');
        }

        return DB::transaction(function () use ($actor, $property, $payer, $brokerRate, $platformTermsDecision, $request, $deferPlatformTerms, $amountType, $fixedAmount): PropertySaiTerm {
            $actor = User::query()->lockForUpdate()->findOrFail($actor->id);
            $locked = Property::query()->whereKey($property->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'published'
                || in_array($locked->review_status, ['submitted', 'under_review', 'rejected_blocked'], true)) {
                throw new ConflictHttpException('عدّل الإعلان أولاً ليعود إلى المسودة، ثم أكد شروط السعي وأرسله للمراجعة من جديد.');
            }

            if ($deferPlatformTerms && ((int) $locked->listing_input_version < 6 || $platformTermsDecision !== null)) {
                throw ValidationException::withMessages(['defer_platform_terms' => ['تأجيل الإقرار متاح لمسودة النموذج الجديد دون قرار قبول أو رفض مسبق.']]);
            }
            $current = $locked->currentSaiTerm()->first();
            $advertiserType = $this->advertiserType($actor);
            $purpose = (string) $locked->purpose;
            $this->validatePayer($purpose, $payer, true);
            if (! in_array($amountType, ['percentage', 'fixed'], true)
                || ($amountType === 'fixed' && $brokerRate !== null)
                || ($amountType === 'percentage' && $fixedAmount !== null)) {
                throw ValidationException::withMessages(['sai_amount_type' => ['اختر نسبة مئوية أو مبلغًا ثابتًا دون الجمع بينهما.']]);
            }

            $version = $request->integer('sai_policy_version', 1);
            $basisAmount = $this->listingBasis($locked);
            if ($version < (int) $locked->sai_policy_version) {
                throw new ConflictHttpException('حدّث التطبيق لتأكيد السعي على السعر الحالي.');
            }
            if ($version === 2) {
                $value = $amountType === 'fixed' ? $fixedAmount : $brokerRate;
                if (!$this->basisMatches($request->input('sai_choice_basis'), $purpose, $locked->currency, $basisAmount)) {
                    throw ValidationException::withMessages(['sai_choice_basis'=>['تغير السعر أو العملة. اختر السعي مرة أخرى.']]);
                }
                if ($value === null || !$this->allowedChoice($purpose, $basisAmount, $amountType, $value)) {
                    $key = $amountType === 'fixed' ? 'fixed_sai_amount' : 'broker_sai_rate_percent';
                    throw ValidationException::withMessages([$key=>['اختر السعي من الخيارات المتاحة للسعر الحالي.']]);
                }
            }
            $noAmountRequested = $amountType === 'percentage' && $brokerRate === null
                && $platformTermsDecision === null && ! $deferPlatformTerms;
            $legacyPersonalRequest = $noAmountRequested && ! $actor->hasMarketplaceProfessionalProfile()
                && ((int) $actor->identity_policy_version !== 0 || ! $actor->isBrokerAccount());
            if ($noAmountRequested && $current && ($current->advertiser_type === 'owner' || $legacyPersonalRequest)
                && $current->purpose === $purpose
                && ($current->payer === $payer || ! $request->has('sai_payer'))) {
                if (! $this->termFitsListing($current, $locked)) {
                    throw new ConflictHttpException('تغيرت حدود السعي. أدخل السعي من جديد قبل المتابعة.');
                }
                return $current;
            }
            // Older ordinary clients sent only the payer. Keep that API
            // working with the equivalent zero-commission platform fallback.
            if ($legacyPersonalRequest) {
                $brokerRate = 0.0;
            }

            $sourceMode = 'platform_fallback';
            $effectiveRate = $version === 2 ? self::completedDealFallbackRate($purpose) : $this->fixedRate($purpose);
            $platformShare = 100.0;
            $brokerShare = 0.0;
            $termsStatus = 'not_required';
            $acceptedAt = null;
            $rejectedAt = null;
            $storedAmountType = 'percentage';
            $storedFixedAmount = null;
            $fixedCurrency = null;

            if ($amountType === 'percentage' && $brokerRate === null) {
                throw ValidationException::withMessages([
                    'broker_sai_rate_percent' => ['حدد نسبة السعي من صفر وحتى الحد المسموح.'],
                ]);
            }

            $max = $this->brokerMaxRate($purpose);
            if ($amountType === 'percentage' && (! is_finite($brokerRate) || $brokerRate < 0 || $brokerRate > $max)) {
                throw ValidationException::withMessages([
                    'broker_sai_rate_percent' => [
                        $purpose === 'sale'
                            ? 'السعي في البيع يجب أن يكون بين 0% و5%.'
                            : 'السعي في الإيجار يجب أن يكون بين 0% و100% من إيجار الشهر الأول.',
                    ],
                ]);
            }

            if ($amountType === 'fixed' && ($fixedAmount === null || ! is_finite($fixedAmount)
                || $fixedAmount < 0 || $fixedAmount > $this->fixedAmountLimit($locked))) {
                throw ValidationException::withMessages(['fixed_sai_amount' => ['أدخل مبلغ سعي صحيحًا ضمن الحد المسموح من سعر العقار أو إيجار الشهر الأول.']]);
            }
            $requestedRate = $amountType === 'fixed' ? null : round($brokerRate, 2);
            $custom = $amountType === 'fixed' ? round($fixedAmount, 2) > 0 : $requestedRate > 0;
            if ($custom) {
                $sourceMode = 'broker_custom';
                $effectiveRate = $amountType === 'fixed' ? 0.0 : $requestedRate;
                if ($amountType === 'fixed') {
                    $storedAmountType = 'fixed';
                    $storedFixedAmount = round($fixedAmount, 2);
                    $fixedCurrency = (string) $locked->currency;
                }
                $platformShare = self::PLATFORM_BROKER_SHARE;
                $brokerShare = self::BROKER_NET_SHARE;

                if (! $deferPlatformTerms && ! in_array($platformTermsDecision, ['accept', 'reject'], true)) {
                    throw ValidationException::withMessages([
                        'platform_terms_decision' => ['يجب قبول أو رفض شرط نسبة التطبيق قبل المتابعة.'],
                    ]);
                }
                $termsStatus = $deferPlatformTerms ? 'pending' : ($platformTermsDecision === 'accept' ? 'accepted' : 'rejected');
                $acceptedAt = $termsStatus === 'accepted' ? now() : null;
                $rejectedAt = $termsStatus === 'rejected' ? now() : null;
            } elseif ($amountType === 'fixed') {
                // Zero selects the same platform fallback in either input mode.
                $requestedRate = 0.0;
            }

            $basis = $purpose === 'sale' ? 'final_sale_value' : 'first_month_rent';
            $nextVersion = ((int) PropertySaiTerm::query()->where('property_id', $locked->id)->max('version')) + 1;

            $candidate = [
                'property_id' => (int) $locked->id,
                'version' => $nextVersion,
                'sai_policy_version' => $version,
                'selection_amount_type' => $version === 2 ? $amountType : null,
                'selection_currency' => $version === 2 ? $locked->currency : null,
                'selection_basis_amount' => $version === 2 ? $basisAmount : null,
                'advertiser_type' => $advertiserType,
                'purpose' => $purpose,
                'source_mode' => $sourceMode,
                'requested_broker_rate_percent' => $requestedRate,
                'sai_rate_percent' => round($effectiveRate, 2),
                'sai_amount_type' => $storedAmountType,
                'fixed_sai_amount' => $storedFixedAmount,
                'fixed_sai_currency' => $fixedCurrency,
                'payer' => $payer,
                'calculation_basis' => $basis,
                'platform_share_percent' => $platformShare,
                'broker_share_percent' => $brokerShare,
                'platform_terms_status' => $termsStatus,
                'platform_terms_accepted_at' => $acceptedAt,
                'platform_terms_rejected_at' => $rejectedAt,
                'created_by_user_id' => (int) $actor->id,
            ];

            if ($current && $this->equivalent($current, $candidate)) {
                return $current;
            }

            $term = PropertySaiTerm::query()->create($candidate);
            $locked->forceFill(['current_sai_term_id' => $term->id, 'sai_policy_version'=>$version])->save();

            $this->audit->record(
                $actor,
                'listing.sai_terms_version_created',
                $locked,
                [
                    'sai_term_id' => $term->id,
                    'version' => $term->version,
                    'advertiser_type' => $advertiserType,
                    'purpose' => $purpose,
                    'source_mode' => $sourceMode,
                    'sai_rate_percent' => (float) $term->sai_rate_percent,
                    'sai_amount_type' => $storedAmountType,
                    'fixed_sai_amount' => $storedFixedAmount,
                    'payer' => $payer,
                    'platform_terms_status' => $termsStatus,
                ],
                $request,
                $actor->id,
            );

            return $term;
        });
    }

    public function assertReadyForSubmission(Property $property, User $advertiser): PropertySaiTerm
    {
        $term = $property->current_sai_term_id
            ? PropertySaiTerm::query()->find($property->current_sai_term_id)
            : null;

        if (! $term) {
            throw new ConflictHttpException('يجب تحديد شروط السعي والطرف الذي يتحمله قبل إرسال الإعلان للمراجعة.');
        }

        $advertiserType = $this->termAdvertiserType($advertiser, $term);
        if ($term->purpose !== $property->purpose || $term->advertiser_type !== $advertiserType) {
            throw new ConflictHttpException('تغير نوع الإعلان أو صفة المعلن. أعد تأكيد شروط السعي قبل المتابعة.');
        }

        if (! $this->termFitsListing($term, $property)) {
            throw new ConflictHttpException('السعي خارج الحد المسموح لسعر الإعلان أو عملته. عدّل السعي قبل المتابعة.');
        }
        $this->validatePayer($term->purpose, $term->payer);
        $fixed = (int) $term->sai_policy_version === 2 ? self::ZERO_FALLBACK_RATE : $this->fixedRate($term->purpose);

        if ($advertiserType === 'owner') {
            if ($term->source_mode !== 'owner_fixed'
                || $term->sai_amount_type !== 'percentage'
                || abs((float) $term->sai_rate_percent - $fixed) > 0.001
                || (float) $term->platform_share_percent !== 100.0
                || (float) $term->broker_share_percent !== 0.0) {
                throw new ConflictHttpException('شروط سعي المالك غير مطابقة للسياسة المعتمدة. أعد تحديد من يتحمل السعي.');
            }
            return $term;
        }

        if ($term->sai_amount_type === 'fixed') {
            if ($term->source_mode !== 'broker_custom'
                || ! $this->hasValidCustomShare($term)
                || ! in_array($term->platform_terms_status, ['accepted', 'pending'], true)) {
                throw new ConflictHttpException('راجع مبلغ السعي الثابت وعملته وحدوده قبل إرسال الإعلان.');
            }
            return $term;
        }

        $requested = (float) ($term->requested_broker_rate_percent ?? -1);
        if ($requested < 0) {
            throw new ConflictHttpException('حدد نسبة السعي قبل إرسال الإعلان.');
        }

        if ($requested > 0) {
            if ($term->source_mode !== 'broker_custom'
                || abs((float) $term->sai_rate_percent - $requested) > 0.001
                || ! $this->hasValidCustomShare($term)
                || ! in_array($term->platform_terms_status, ['accepted', 'pending'], true)) {
                throw new ConflictHttpException('يجب قبول شرط نسبة التطبيق من مبلغ السعي قبل نشر الإعلان.');
            }
            return $term;
        }

        $fallbackRates = (int) $term->sai_policy_version === 2
            ? [self::ZERO_FALLBACK_RATE, self::completedDealFallbackRate($term->purpose)]
            : [$fixed];
        if ($term->source_mode !== 'platform_fallback'
            || ! in_array((float) $term->sai_rate_percent, $fallbackRates, true)
            || (float) $term->platform_share_percent !== 100.0
            || (float) $term->broker_share_percent !== 0.0) {
            throw new ConflictHttpException('سعي 0% يجب أن يفعّل السعي الثابت تلقائيًا.');
        }

        return $term;
    }

    public function publicData(Property $property): ?array
    {
        $term = $this->currentTerm($property);
        if (! $term || $term->purpose !== $property->purpose) {
            return null;
        }

        $rate = self::publicRate($term);
        $payer = self::publicPayer($term);
        $label = $this->payerLabel($term->purpose, $payer);
        $fixed = self::publicFixedSai($term, $this->listingBasis($property));

        return [
            'rate_percent' => $fixed === null ? $rate : null,
            'amount_type' => $fixed === null ? 'percentage' : 'fixed',
            'fixed_amount' => $fixed['amount'] ?? null,
            'currency' => $fixed['currency'] ?? null,
            'payer' => $payer,
            'payer_label' => $label,
            'calculation_basis' => $term->calculation_basis,
            'display_text' => $fixed !== null
                ? 'السعي '.$this->formatRate($fixed['amount']).' '.$fixed['currency'].' - يتحمله '.$label
                : 'السعي '.$this->formatRate($rate).'% - يتحملها '.$label,
        ];
    }

    /** Keep the publisher's amount display for a zero selection with a percentage-based platform fee. */
    public static function publicFixedSai(object $term, ?float $currentBasis = null): ?array
    {
        if (($term->sai_amount_type ?? '') === 'fixed') {
            return ['amount'=>(float) $term->fixed_sai_amount, 'currency'=>$term->fixed_sai_currency];
        }
        if (($term->selection_amount_type ?? null) !== 'fixed' || ($term->source_mode ?? null) !== 'platform_fallback') {
            return null;
        }
        // The zero choice still uses a percentage platform fee. Its amount on
        // the current listing follows the current price, while the immutable
        // selection basis remains available to historical conversation snapshots.
        $basis = $currentBasis !== null && is_finite($currentBasis) && $currentBasis > 0
            ? $currentBasis : (float) $term->selection_basis_amount;
        return ['amount'=>round($basis * (self::publicRate($term) / 100), 2),
            'currency'=>$term->selection_currency];
    }

    public static function publicRate(object $term): float
    {
        return self::hasModernFallback($term) ? self::completedDealFallbackRate($term->purpose) : (float) $term->sai_rate_percent;
    }

    public static function publicPayer(object $term): string
    {
        return self::hasModernFallback($term) ? ($term->purpose === 'rent' ? 'tenant' : 'buyer') : $term->payer;
    }

    private static function hasModernFallback(object $term): bool
    {
        return (int) ($term->sai_policy_version ?? 1) === 2 && $term->source_mode === 'platform_fallback';
    }

    private static function completedDealFallbackRate(string $purpose): float
    {
        return $purpose === 'rent' ? self::OWNER_RENT_RATE : self::ZERO_FALLBACK_RATE;
    }

    public function policy(User $advertiser, string $purpose, int $version = 1): array
    {
        $type = $this->advertiserType($advertiser);
        return [
            'configured' => false,
            'sai_policy_version' => $version,
            'allowed_rate_percents' => $this->choices($purpose),
            'zero_fallback_rate_percent' => $version === 2 ? self::completedDealFallbackRate($purpose) : $this->fixedRate($purpose),
            'advertiser_type' => $type,
            'purpose' => $purpose,
            'payer' => $purpose === 'rent' ? 'tenant' : 'buyer',
            'payer_label' => $purpose === 'rent' ? 'المستأجر' : 'المشتري',
            'fixed_rate_percent' => $version === 2 ? self::completedDealFallbackRate($purpose) : $this->fixedRate($purpose),
            'broker_max_rate_percent' => $this->brokerMaxRate($purpose),
            'professional_platform_share_percent' => self::PLATFORM_BROKER_SHARE,
            'fallback_platform_share_percent' => 100.0,
            'platform_terms_message' => $this->platformTermsMessage(self::PLATFORM_BROKER_SHARE),
            'requires_configuration' => true,
            'amount_types' => ['percentage', 'fixed'],
        ];
    }

    public function managementData(Property $property, User $advertiser): array
    {
        $term = $this->currentTerm($property);
        $type = $term ? $this->termAdvertiserType($advertiser, $term) : $this->advertiserType($advertiser);
        $purpose = (string) $property->purpose;

        if (! $term || $term->purpose !== $purpose || $term->advertiser_type !== $type) {
            return $this->policy($advertiser, $purpose, (int) ($property->sai_policy_version ?? 1));
        }

        return array_merge($this->policy($advertiser, $purpose, (int) $term->sai_policy_version), [
            'configured' => true,
            'sai_policy_version' => (int) $term->sai_policy_version,
            'selection_amount_type' => $term->selection_amount_type ?? $term->sai_amount_type,
            'selection_basis_amount' => $term->selection_basis_amount,
            'selection_currency' => $term->selection_currency,
            'term_id' => (int) $term->id,
            'version' => (int) $term->version,
            'advertiser_type' => $term->advertiser_type,
            'purpose' => $term->purpose,
            'source_mode' => $term->source_mode,
            'requested_broker_rate_percent' => $term->requested_broker_rate_percent !== null
                ? (float) $term->requested_broker_rate_percent
                : null,
            'sai_rate_percent' => self::publicRate($term),
            'sai_amount_type' => $term->sai_amount_type,
            'fixed_sai_amount' => $term->fixed_sai_amount,
            'fixed_sai_currency' => $term->fixed_sai_currency,
            'payer' => self::publicPayer($term),
            'payer_label' => $this->payerLabel($term->purpose, self::publicPayer($term)),
            'calculation_basis' => $term->calculation_basis,
            'platform_share_percent' => (float) $term->platform_share_percent,
            'broker_share_percent' => (float) $term->broker_share_percent,
            'platform_terms_status' => $this->hasPlatformConsent($term) ? 'accepted' : $term->platform_terms_status,
            'requires_platform_terms_acceptance' => $term->source_mode === 'broker_custom'
                && ! $this->hasPlatformConsent($term),
            'platform_terms_message' => $term->source_mode === 'broker_custom'
                ? $this->platformTermsMessage((float) $term->platform_share_percent)
                : null,
            'public_display_text' => $this->publicData($property)['display_text'] ?? null,
            'created_at' => optional($term->created_at)->toIso8601String(),
        ]);
    }

    public function currentTerm(Property $property): ?PropertySaiTerm
    {
        if (! $property->current_sai_term_id) {
            return null;
        }
        return PropertySaiTerm::query()->find($property->current_sai_term_id);
    }

    public function hasPlatformConsent(PropertySaiTerm $term): bool
    {
        if ($term->platform_terms_status === 'accepted') return true;
        return $term->platform_terms_status === 'pending'
            && DB::table('property_sai_attestations')->where('property_id', $term->property_id)
                ->where('sai_term_id', $term->id)->where('user_id', $term->created_by_user_id)->exists();
    }

    public function assertSettlementConsent(PropertySaiTerm $term): void
    {
        if ($term->platform_terms_status === 'pending' && ! $this->hasPlatformConsent($term)) {
            throw new ConflictHttpException('أكمل إقرار مستحق المنصة في إعلاناتي قبل تسجيل إتمام الصفقة. لا نغيّر شروط المحادثة المحفوظة.');
        }
    }

    public function calculateSaiAmount(PropertySaiTerm $term, float $basisAmount): array
    {
        if (! is_finite($basisAmount) || $basisAmount < 0) {
            throw ValidationException::withMessages(['amount' => ['Amount must not be negative.']]);
        }
        $total = $term->sai_amount_type === 'fixed'
            ? round((float) $term->fixed_sai_amount, 2)
            : round($basisAmount * ((float) $term->sai_rate_percent / 100), 2);
        $platform = round($total * ((float) $term->platform_share_percent / 100), 2);
        return [
            'total_sai' => $total,
            'platform_share' => $platform,
            'broker_share' => round($total - $platform, 2),
        ];
    }

    public function completedDealCharges(PropertySaiTerm $term, float $basisAmount): array
    {
        $amounts = $this->calculateSaiAmount($term, $basisAmount);
        if ($term->source_mode === 'platform_fallback') {
            $rent = $term->purpose === 'rent';
            $rate = self::completedDealFallbackRate($term->purpose);
            $fee = round($basisAmount * $rate / 100, 2);

            return [
                'total_sai' => $fee, 'platform_share' => $fee, 'broker_share' => 0.0,
                'debtor_role' => $rent ? 'renter' : 'buyer', 'sai_payer' => $rent ? 'tenant' : 'buyer',
                'sai_rate_percent' => $rate,
            ];
        }

        if ($term->source_mode === 'broker_custom') {
            $amounts['platform_share'] = round($amounts['total_sai'] * self::PLATFORM_BROKER_SHARE / 100, 2);
            $amounts['broker_share'] = round($amounts['total_sai'] - $amounts['platform_share'], 2);
        }

        return $amounts + [
            'debtor_role' => 'broker', 'sai_payer' => $term->payer,
            'sai_rate_percent' => $term->sai_amount_type === 'fixed' ? null : $term->sai_rate_percent,
        ];
    }

    private function hasValidCustomShare(PropertySaiTerm $term): bool
    {
        // Existing terms are immutable and may still be awaiting editorial approval.
        $share = (float) $term->platform_share_percent;
        return ($share === self::PLATFORM_BROKER_SHARE || ((int) $term->sai_policy_version < 2 && $share === self::PREVIOUS_PLATFORM_SHARE))
            && (float) $term->broker_share_percent === 100.0 - $share;
    }

    private function platformTermsMessage(float $share): string
    {
        return 'حصة المنصة تحسب على ناشر الإعلان بنسبة '.$this->formatRate($share).'% من مبلغ السعي عند إتمام الصفقة.';
    }

    private function termAdvertiserType(User $user, PropertySaiTerm $term): string
    {
        // Historical owner terms keep their original rates, shares and payer
        // regardless of today's marketplace role or enrollment.
        return $term->advertiser_type === 'owner' ? 'owner' : $this->advertiserType($user);
    }

    public function advertiserType(User $user): string
    {
        if ($user->broker_enrolled_at !== null) return 'broker';

        return $user->hasApprovedVerificationProfile(AccountVerificationProfile::TYPE_OFFICE) ? 'office' : 'broker';
    }

    public function fixedRate(string $purpose): float
    {
        return $purpose === 'rent' ? self::OWNER_RENT_RATE : self::OWNER_SALE_RATE;
    }

    public function maximumFixedAmount(string $purpose, float $basis): float
    {
        return min(self::MAX_FIXED_AMOUNT, $this->amountAtRate($basis, (int) $this->brokerMaxRate($purpose)));
    }

    private function amountAtRate(float $basis, int $rate): float
    {
        if (!is_finite($basis) || $basis <= 0) return 0.0;
        $basis = min($basis, 9999999999999.99);
        $basisCents = (int) round($basis * 100);
        if ($basisCents / 100 > $basis) $basisCents--;
        return intdiv($basisCents * $rate, 100) / 100;
    }

    private function choices(string $purpose): array
    {
        return $purpose === 'rent' ? self::RENT_CHOICES : self::SALE_CHOICES;
    }

    private function allowedChoice(string $purpose, float $basis, string $mode, float $value): bool
    {
        if (!is_finite($basis) || $basis <= 0 || !is_finite($value) || $value < 0) return false;
        foreach ($this->choices($purpose) as $rate) {
            $choice = $mode === 'fixed' ? $this->amountAtRate($basis, $rate) : (float) $rate;
            if ($choice <= self::MAX_FIXED_AMOUNT && $choice === $value) return true;
        }
        return false;
    }

    public function basisMatches(?string $signature, string $purpose, string $currency, float $basis): bool
    {
        $parts = explode('|', $signature ?? '');
        return count($parts) === 3 && $parts[0] === $purpose && $parts[1] === $currency && $basis > 0
            && preg_match('/^\d+(?:\.\d{1,2})?$/D', $parts[2]) && (float) $parts[2] === $basis;
    }

    private function fixedAmountLimit(Property $property): float
    {
        return $this->maximumFixedAmount((string) $property->purpose, $this->listingBasis($property));
    }

    public function listingBasis(Property $property): float
    {
        $basis = $property->price;
        if ($property->purpose === 'rent') {
            // A legacy price represents one month only when there was no multi-month advance.
            $legacyMonthly = (int) $property->listing_input_version < 6 && (int) ($property->advance_months ?? 1) === 1;
            $basis = $property->monthly_rent ?? ($legacyMonthly ? $property->price : 0);
        }
        return (float) $basis;
    }

    private function termFitsListing(PropertySaiTerm $term, Property $property): bool
    {
        if ($term->purpose !== $property->purpose || (int) $term->property_id !== (int) $property->id) return false;
        if ((int) $property->sai_policy_version >= 2 && (int) $term->sai_policy_version < 2) return false;
        if ((int) $term->sai_policy_version >= 2) {
            $basis = $this->listingBasis($property);
            $mode = $term->selection_amount_type;
            $value = $term->sai_amount_type === 'fixed' ? $term->fixed_sai_amount : $term->requested_broker_rate_percent;
            if (!in_array($mode, ['fixed','percentage'], true) || $value === null
                || ($value > 0 && $mode !== $term->sai_amount_type) || $term->selection_currency !== $property->currency
                || $term->selection_basis_amount !== $basis || !$this->allowedChoice($property->purpose, $basis, $mode, $value)) return false;
        }
        if ($term->sai_amount_type === 'fixed') {
            return $term->fixed_sai_currency === $property->currency
                && (float) $term->fixed_sai_amount > 0
                && (float) $term->fixed_sai_amount <= $this->fixedAmountLimit($property);
        }
        $max = $this->brokerMaxRate($property->purpose);
        return $term->sai_amount_type === 'percentage'
            && $term->sai_rate_percent !== null && $term->sai_rate_percent >= 0 && $term->sai_rate_percent <= $max
            && ($term->requested_broker_rate_percent === null
                || ($term->requested_broker_rate_percent >= 0 && $term->requested_broker_rate_percent <= $max));
    }

    public function detachInvalidDraftTerm(Property $property): void
    {
        $term = $this->currentTerm($property);
        if ($term && ! $this->termFitsListing($term, $property)) {
            // Previous contacts and settlements retain the immutable term ID.
            $property->current_sai_term_id = null;
        }
    }

    public function brokerMaxRate(string $purpose): float
    {
        return $purpose === 'rent' ? self::BROKER_RENT_MAX : self::BROKER_SALE_MAX;
    }

    /** Unsubmitted editor values require a known sale price or one month's rent. */
    public function draftAmountFits(array $facts, string $mode): bool
    {
        $purpose = $facts['purpose'] ?? null;
        if (!in_array($purpose, ['sale', 'rent'], true) || !in_array($mode, ['fixed', 'percentage'], true)) return false;
        $basis = $facts[$purpose === 'rent' ? 'monthly_rent' : 'price'] ?? null;
        $amount = $facts[$mode === 'fixed' ? 'fixed_sai_amount' : 'broker_sai_rate_percent'] ?? null;
        if (!is_numeric($basis) || !is_finite((float) $basis) || (float) $basis <= 0 || !is_numeric($amount)
            || !preg_match('/^(?:\d+(?:\.\d{0,2})?|\.\d{1,2})$/D', (string) $amount)) return false;
        if ((int) ($facts['sai_policy_version'] ?? 1) === 2) {
            return $this->allowedChoice($purpose, (float) $basis, $mode, (float) $amount);
        }
        $maximum = $mode === 'fixed' ? $this->maximumFixedAmount($purpose, (float) $basis) : $this->brokerMaxRate($purpose);
        return (float) $amount <= $maximum;
    }

    private function validatePayer(string $purpose, string $payer, bool $newConfiguration = false): void
    {
        // Old immutable terms remain readable/settleable. Every new version
        // follows the owner's October 13 customer-paid policy.
        $allowed = $newConfiguration
            ? [$purpose === 'rent' ? 'tenant' : 'buyer']
            : ($purpose === 'rent' ? ['landlord', 'tenant'] : ['seller', 'buyer']);
        if (! in_array($payer, $allowed, true)) {
            throw ValidationException::withMessages([
                'sai_payer' => [
                    $purpose === 'rent'
                        ? 'السعي في الشروط الجديدة يتحمله المستأجر.'
                        : 'السعي في الشروط الجديدة يتحمله المشتري.',
                ],
            ]);
        }
    }

    private function payerLabel(string $purpose, string $payer): string
    {
        return match ([$purpose, $payer]) {
            ['sale', 'seller'] => 'البائع',
            ['sale', 'buyer'] => 'المشتري',
            ['rent', 'landlord'] => 'المؤجر',
            ['rent', 'tenant'] => 'المستأجر',
            default => 'الطرف المحدد',
        };
    }

    private function formatRate(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    private function equivalent(PropertySaiTerm $current, array $candidate): bool
    {
        foreach ([
            'sai_policy_version','selection_currency','selection_amount_type','advertiser_type', 'purpose', 'source_mode', 'payer', 'calculation_basis', 'platform_terms_status', 'sai_amount_type', 'fixed_sai_currency',
        ] as $key) {
            if ((string) $current->{$key} !== (string) $candidate[$key]) return false;
        }
        foreach ([
            'selection_basis_amount','requested_broker_rate_percent', 'sai_rate_percent', 'platform_share_percent', 'broker_share_percent', 'fixed_sai_amount',
        ] as $key) {
            $a = $current->{$key};
            $b = $candidate[$key];
            if ($a === null || $b === null) {
                if ($a !== null || $b !== null) return false;
                continue;
            }
            if (abs((float) $a - (float) $b) > 0.001) return false;
        }
        return true;
    }
}
