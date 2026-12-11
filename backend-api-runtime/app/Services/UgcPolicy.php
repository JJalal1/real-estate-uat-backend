<?php

namespace App\Services;

use App\Models\User;
use DateTimeImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

final class UgcPolicy
{
    public const CLIENT_HEADER = 'X-Aqari-UGC';

    public function current(): ?array
    {
        if (!config('ugc_policy.enabled')) {
            return null;
        }

        $policy = [
            'version' => trim((string) config('ugc_policy.version')),
            'effective_at' => trim((string) config('ugc_policy.effective_at')),
            'locale' => trim((string) config('ugc_policy.locale')),
            'terms_url' => trim((string) config('ugc_policy.terms_url')),
            'rules_url' => trim((string) config('ugc_policy.rules_url')),
        ];
        $effective = DateTimeImmutable::createFromFormat(DATE_ATOM, $policy['effective_at']);
        if (config('legal_documents.use_for_ugc')) {
            $library = app(LegalDocuments::class);
            $terms = $library->matchesUgc('terms', $policy, $this->approvalReference());
            $rules = $library->matchesUgc('ugc', $policy, $this->approvalReference());
            $policy['terms_url'] = $terms['url'] ?? '';
            $policy['rules_url'] = $rules['url'] ?? '';
            $policy['terms_sha256'] = $terms['sha256'] ?? null;
            $policy['rules_sha256'] = $rules['sha256'] ?? null;
        }

        if (!preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\z/', $policy['version'])
            || !$effective || $effective->format(DATE_ATOM) !== $policy['effective_at'] || $effective > now()
            || !preg_match('/\A[a-z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $policy['locale'])
            || strlen($policy['locale']) > 32
            || !$this->isHttpsUrl($policy['terms_url']) || !$this->isHttpsUrl($policy['rules_url'])
            || $this->approvalReference() === '' || strlen($this->approvalReference()) > 160) {
            $this->fail('ugc_policy_unavailable', 'تعذّر تحميل الإصدار الساري من شروط النشر. حاول لاحقًا.', 503);
        }

        return ['id' => hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR))] + $policy;
    }

    public function accepted(User $user, array $policy): bool
    {
        return DB::table('ugc_policy_acceptances')
            ->where('user_id', $user->id)
            ->where('policy_id', $policy['id'])
            ->exists();
    }

    public function accept(User $user, string $policyId): array
    {
        $policy = $this->current();
        if (!$policy || !hash_equals($policy['id'], $policyId)) {
            $this->fail('ugc_policy_changed', 'تغيّر إصدار شروط النشر. راجع الإصدار الحالي.', 409);
        }

        DB::table('ugc_policy_acceptances')->insertOrIgnore([
            'user_id' => $user->id,
            'policy_id' => $policy['id'],
            'policy' => json_encode($policy, JSON_THROW_ON_ERROR),
            'approval_reference' => $this->approvalReference(),
            'accepted_at' => now(),
        ]);

        return $policy;
    }

    public function requireAcceptance(User $user, bool $supportsPolicy): void
    {
        $policy = $this->current();
        if (!$policy || $this->accepted($user, $policy)) {
            return;
        }

        $message = $supportsPolicy
            ? 'وافق على شروط الاستخدام وقواعد النشر قبل إنشاء المحتوى.'
            : 'وافق على شروط النشر من الموقع أو الإصدار المحدّث باستخدام الحساب نفسه. يمكنك متابعة التصفح.';
        $this->fail('ugc_policy_acceptance_required', $message, $supportsPolicy ? 428 : 422, [
            'policy' => $policy,
            'errors' => ['policy' => [$message]],
        ]);
    }

    private function approvalReference(): string
    {
        return trim((string) config('ugc_policy.approval_reference'));
    }

    private function isHttpsUrl(string $url): bool
    {
        if (strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts = parse_url($url);

        return ($parts['scheme'] ?? '') === 'https'
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    private function fail(string $code, string $message, int $status, array $extra = []): never
    {
        throw new HttpResponseException(response()->json([
            'code' => $code,
            'message' => $message,
        ] + $extra, $status)->header('Cache-Control', 'private, no-store'));
    }
}
