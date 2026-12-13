<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class RegistrationTerms
{
    public function __construct(private readonly LegalDocuments $legal) {}

    public function current(string $language): ?array
    {
        if (!config('legal_documents.registration_required')) return null;

        $terms = $this->legal->current('terms', $language);
        $privacy = $this->legal->current('privacy', $language);
        if (!$terms || !$privacy) {
            $this->reject('registration_terms_unavailable', 'تعذّر تحميل اتفاقية المستخدم وسياسة الخصوصية. حاول لاحقًا.', 503);
        }

        $identity = array_intersect_key($terms, array_flip(['key', 'version', 'locale', 'effective_at', 'sha256']));

        return ['id' => hash('sha256', json_encode(['registration_terms', $identity], JSON_THROW_ON_ERROR))]
            + $terms + ['privacy_url' => $privacy['url']];
    }

    public function requireDecision(Request $request): ?array
    {
        $locale = $request->input('terms_locale');
        $language = is_string($locale) && preg_match('/\Aen(?:-[A-Z]{2})?\z/', $locale) ? 'en' : 'ar';
        $policy = $this->current($language);
        if (!$policy) return null;

        $id = $request->input('terms_id');
        if (!is_string($id) || !$request->boolean('terms_accepted') || !$request->boolean('age_confirmed')) {
            $this->reject('registration_terms_required', 'اقرأ اتفاقية المستخدم ووافق عليها وأكّد أنك أتممت 18 عامًا.', 422);
        }
        if (!hash_equals($policy['id'], $id)) {
            $this->reject('registration_terms_changed', 'تغيّر إصدار اتفاقية المستخدم. اقرأ الإصدار الساري ووافق عليه.', 409);
        }

        return $policy;
    }

    public function record(User $user, ?array $policy): void
    {
        if (!$policy) return;

        DB::table('ugc_policy_acceptances')->insertOrIgnore([
            'user_id' => $user->id,
            'policy_id' => $policy['id'],
            'policy' => json_encode(['kind' => 'registration_terms', 'age_confirmed' => true] + $policy, JSON_THROW_ON_ERROR),
            'approval_reference' => 'legal:'.$policy['key'].'/'.$policy['version'],
            'accepted_at' => now(),
        ]);
    }

    private function reject(string $code, string $message, int $status): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status)
            ->header('Cache-Control', 'private, no-store'));
    }
}
