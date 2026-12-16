<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AiProviderAccess
{
    public const PURPOSES = [
        'search_text'=>'نص البحث عن العقارات',
        'listing_text'=>'نص وحقائق مسودة الإعلان',
        'property_question'=>'سؤال عن إعلان منشور',
        'voice'=>'الصوت للتفريغ',
        'support_text'=>'نص المحادثة مع المساعد',
        'support_image'=>'الصورة التي تختارها لمساعد الدعم',
        'duplicate_image'=>'صور الإعلان للمساعدة في مراجعة التشابه',
        'listing_index'=>'نص الإعلان المنشور للفهرسة الدلالية',
    ];

    public function __construct(private readonly LegalDocuments $legal) {}

    public function actor(Request $request): ?User
    {
        if ($request->attributes->has('stage6_api_token_id')) return $request->user();

        return app(ApiTokenService::class)->authenticate($request, false);
    }

    public function document(): ?array
    {
        return collect($this->legal->index())->firstWhere('key', 'ai');
    }

    public function eligible(?User $user): bool
    {
        if (! config('ai_access.private_enabled') || ! $user || $user->account_status !== User::STATUS_ACTIVE
            || $user->supportAccountRestriction()) {
            return false;
        }
        return $this->eligibleRoster()->where('eligible.user_id', $user->id)->exists();
    }

    private function eligibleRoster(): Builder
    {
        $roster = DB::table('ai_review_eligibilities as eligible');
        $approval = trim((string) config('ai_access.eligibility_approval'));
        $regions = array_values(array_filter(array_map('trim', explode(',', (string) config('ai_access.regions'))),
            static fn (string $code): bool => preg_match('/\A[A-Z]{2}\z/', $code) === 1));

        if (! config('ai_access.private_enabled') || $approval === '' || $regions === []) {
            return $roster->whereRaw('1 = 0');
        }
        return $roster->where('eligible.approval_reference', $approval)->whereIn('eligible.region_code', $regions)
            ->where('eligible.adult_verified_at', '<=', now())->where('eligible.expires_at', '>', now());
    }

    /** Property callers also apply publiclyVisible, which checks the owner's effective restrictions. */
    public function listingIndexGrants(): Builder
    {
        $query = $this->eligibleRoster()
            ->join('users as owner', 'owner.id', '=', 'eligible.user_id')
            ->join('ai_transfer_decisions as decision', 'decision.user_id', '=', 'eligible.user_id')
            ->where('owner.account_status', User::STATUS_ACTIVE)
            ->select('eligible.user_id', 'decision.id');
        $document = $this->document();
        if ($document === null) return $query->whereRaw('1 = 0');

        return $query->where('decision.id', DB::table('ai_transfer_decisions as latest')
            ->select('latest.id')->whereColumn('latest.user_id', 'eligible.user_id')
            ->where('latest.purpose', 'listing_index')->orderByDesc('latest.id')->limit(1))
            ->where('decision.decision', 'accepted')
            ->where('decision.version', $document['version'])
            ->where('decision.document_sha256', $document['sha256']);
    }

    public function lastDecision(int $userId, string $purpose): ?object
    {
        return DB::table('ai_transfer_decisions')->where('user_id', $userId)
            ->where('purpose', $purpose)->latest('id')->first();
    }

    public function accepted(?object $decision, ?array $document): bool
    {
        return $document && $decision && $decision->decision === 'accepted'
            && $decision->version === $document['version'] && hash_equals($decision->document_sha256, $document['sha256']);
    }

    /** Check again on each provider retry. Queued work supplies each data subject explicitly. */
    public function authorizeTransfer(array $purposes, ?array $subjectIds = null): array
    {
        $document = $this->document();
        if ($purposes === [] || ! $document || ! config('ai_access.private_enabled')) $this->unavailable();
        // Cloud Tasks supplies a service identity, while the signed event supplies the data subject.
        $actor = config('cloud_events.worker_only') ? null : $this->actor(request());
        $subjectIds ??= $actor ? [(int) $actor->id] : [];
        if ($subjectIds === []) $this->unavailable();
        $subjects = array_values(array_unique(array_map('intval', $subjectIds)));
        foreach ($subjects as $id) {
            if (! $this->eligible(User::query()->find($id, ['id', 'account_status']))) $this->unavailable();
            foreach ($purposes as $purpose) {
                if ($this->accepted($this->lastDecision($id, $purpose), $document)) continue;
                if (! $actor || (int) $actor->id !== $id || ! isset(self::PURPOSES[$purpose])) $this->unavailable();
                throw new HttpResponseException(response()->json([
                    'code'=>'ai_consent_required',
                    'message'=>'راجع موافقة إرسال البيانات إلى Gemini قبل استخدام هذه الميزة.',
                    'consent'=>['purpose'=>$purpose, 'label'=>self::PURPOSES[$purpose], 'document'=>$document],
                ], 428)->header('Cache-Control', 'no-store'));
            }
        }
        return $subjects;
    }

    private function unavailable(): never
    {
        throw new HttpResponseException(response()->json([
            'code'=>'ai_policy_unavailable', 'message'=>'المساعد غير متاح لهذا الطلب. يمكنك استخدام البحث والفلاتر العادية.',
        ], 503)->header('Cache-Control', 'no-store'));
    }
}
