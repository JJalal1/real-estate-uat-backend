<?php

namespace App\Services;

use App\Models\User;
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
        $approval = trim((string) config('ai_access.eligibility_approval'));
        $regions = array_values(array_filter(array_map('trim', explode(',', (string) config('ai_access.regions'))),
            static fn (string $code): bool => preg_match('/\A[A-Z]{2}\z/', $code) === 1));
        if ($approval === '' || $regions === []) return false;

        return DB::table('ai_review_eligibilities')->where('user_id', $user->id)
            ->where('approval_reference', $approval)->whereIn('region_code', $regions)
            ->where('adult_verified_at', '<=', now())->where('expires_at', '>', now())->exists();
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
    public function authorizeTransfer(array $purposes, ?array $subjectIds = null): void
    {
        $document = $this->document();
        if ($purposes === [] || ! $document || ! config('ai_access.private_enabled')) $this->unavailable();
        $actor = $this->actor(request());
        $subjectIds ??= $actor ? [(int) $actor->id] : [];
        if ($subjectIds === []) $this->unavailable();
        foreach (array_unique($subjectIds) as $id) {
            if (! $this->eligible(User::query()->find($id))) $this->unavailable();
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
    }

    private function unavailable(): never
    {
        throw new HttpResponseException(response()->json([
            'code'=>'ai_policy_unavailable', 'message'=>'المساعد غير متاح لهذا الطلب. يمكنك استخدام البحث والفلاتر العادية.',
        ], 503)->header('Cache-Control', 'no-store'));
    }
}
