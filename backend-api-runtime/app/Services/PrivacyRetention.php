<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class PrivacyRetention
{
    public const CATEGORIES = [
        'R01'=>'account_identity', 'R02'=>'sessions_devices', 'R03'=>'verification',
        'R04'=>'drafts_uploads', 'R05'=>'listing_media', 'R06'=>'proofs',
        'R07'=>'shared_content_evidence', 'R08'=>'financial_contracts', 'R09'=>'audit',
        'R10'=>'preferences_search', 'R11'=>'ai_interaction_consent', 'R12'=>'provider_derived',
        'R13'=>'backups_processors', 'R14'=>'legal_holds',
    ];

    public function disposition(string $category, int $userId, ?CarbonInterface $anchor): array
    {
        if (! isset(self::CATEGORIES[$category])) return ['status'=>'unknown_category'];
        if ($this->held($category, $userId)) return ['status'=>'held'];

        $approval = trim((string) config('privacy_retention.approval_reference'));
        $days = $this->rule($category)['days'] ?? null;
        if ($approval === '' || ! is_int($days) || $days < 0 || $anchor === null) {
            return ['status'=>'awaiting_policy'];
        }
        $due = $anchor->copy()->addDays($days);

        return ['status'=>$due->isFuture() ? 'retained' : 'eligible_for_review',
            'due_at'=>$due->toIso8601String(), 'approval_reference'=>$approval];
    }

    public function permitsCleanup(string $category): bool
    {
        $rule = $this->rule($category);

        return config('privacy_retention.cleanup_enabled') === true
            && trim((string) config('privacy_retention.approval_reference')) !== ''
            && ($rule['purge'] ?? false) === true
            && is_int($rule['days'] ?? null) && $rule['days'] >= 0;
    }

    public function mayPurge(string $category, int $userId, ?CarbonInterface $anchor): bool
    {
        return $this->permitsCleanup($category)
            && $this->disposition($category, $userId, $anchor)['status'] === 'eligible_for_review';
    }

    private function rule(string $category): array
    {
        $rules = config('privacy_retention.rules');
        $rules = is_string($rules) ? json_decode($rules, true) : $rules;

        return is_array($rules[$category] ?? null) ? $rules[$category] : [];
    }

    public function held(string $category, int $userId): bool
    {
        return DB::table('privacy_retention_holds')->where('user_id', $userId)
            ->whereIn('category', [$category, 'R14'])->whereNull('released_at')->exists();
    }
}
