<?php

namespace App\Services\ContentModeration;

use App\Models\AdvertiserRating;
use App\Models\AuditLog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationReviewDecision;
use App\Models\ConversationReport;
use App\Models\ListingComment;
use App\Models\ListingVideo;
use App\Models\ModerationViolation;
use App\Models\PrivateMessage;
use App\Models\PrivateMessageAccessEvent;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\SupportCase;
use App\Models\SupportModerationAction;
use App\Models\SupportTaskEvent;
use App\Models\User;
use App\Services\ListingWorkflowService;
use App\Services\SupportReportEvidence;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class ViolationLedger
{
    public const SEVERITIES = ['minor', 'moderate', 'serious'];

    private const PUBLIC_TARGETS = [
        'listing' => 'listing', 'listing_image' => 'image', 'listing_video' => 'video',
        'comment' => 'comment', 'rating' => 'rating',
    ];

    private const LISTING_FIELDS = ['id', 'title', 'description', 'price', 'currency', 'address', 'purpose', 'status'];

    public function __construct(
        private readonly ContentModerationService $content,
        private readonly EnforcementPolicy $policy,
    ) {}

    public static function currentUgcVersion(): ?string
    {
        $version = trim((string) config('ugc_policy.version'));

        return config('ugc_policy.enabled') && preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}\z/', $version)
            ? $version : null;
    }

    /** Consume the adjudication row, never a scan-only hold/block or a count of reports. */
    public function recordPublicReview(ContentModerationEvent $event, ContentModerationReviewDecision $decision, string $severity): ?ModerationViolation
    {
        if ($event->is_private || $event->status !== 'rejected' || $event->human_decision !== 'reject'
            || (int) $decision->event_id !== (int) $event->id || $decision->decision !== 'reject'
            || $decision->reason !== 'policy_violation' || !$event->actor_user_id
            || !$event->input_hash || (int) $event->actor_user_id === (int) $decision->reviewer_id
            || in_array('personal_data', $event->categories ?? [], true)) return null;

        $preview = AuditLog::query()->where('actor_user_id', $decision->reviewer_id)
            ->where('action', 'content_moderation.review.opened')->where('subject_type', 'ContentModerationEvent')
            ->where('subject_id', $event->id)->latest('id')->first(['metadata'])?->metadata;
        if (($preview['visible_candidate'] ?? false) !== true
            || (int) ($preview['revision'] ?? 0) !== (int) $decision->event_revision - 1) return null;

        $type = match ($event->surface) {
            'listing', 'comment', 'rating' => $event->surface,
            'public_name' => 'account',
            default => 'public_text',
        };
        // The rejected payload is a proposed write. Its hash can deduplicate
        // retries, but cannot prove the currently published version violates policy.
        $occurrence = $this->content->fingerprint([
            'submission', (int) $event->actor_user_id, $event->surface, $event->subject_type,
            $event->subject_id, $event->input_hash,
        ]);

        return $this->record((int) $event->actor_user_id, (int) $decision->reviewer_id, $severity, [
            'content_type' => $type, 'content_id' => $event->subject_id,
            'source_type' => 'public_review', 'source_id' => $decision->id, 'source_event_id' => $event->id,
            'fingerprint' => $occurrence, 'policy_version' => $event->ugc_policy_version,
            'catalog_revision' => $event->catalog_revision,
        ]);
    }

    public function canReviewReport(User $actor, SupportCase $case): bool
    {
        return match ($case->target_type) {
            'listing', 'listing_image', 'listing_video' => $actor->hasPermission('listings.moderate'),
            'comment', 'rating' => $actor->hasPermission('content.moderate'),
            'conversation_thread' => $actor->hasPermission('conversations.review_private')
                && $actor->hasPermission('support.moderate_reported_accounts'),
            default => false,
        };
    }

    /** ID-only capability lookup. The existing audited endpoint opens private text. */
    public function reviewedPrivateReports(User $actor, Collection $caseIds): Collection
    {
        if ($caseIds->isEmpty() || !$actor->hasPermission('conversations.review_private')
            || !$actor->hasPermission('support.moderate_reported_accounts')) return collect();

        return ConversationReport::query()->whereIn('support_case_id', $caseIds)->whereNotNull('reported_message_id')
            ->whereIn('id', PrivateMessageAccessEvent::query()->where('actor_user_id', $actor->id)
                ->where('action', 'opened_reported_private_content')->select('conversation_report_id'))
            ->pluck('reported_message_id', 'support_case_id');
    }

    /** Caller holds the account and review-task locks and has checked claim/ownership. */
    public function evidenceFor(User $actor, User $target, SupportCase $case): ?array
    {
        if (!$this->canReviewReport($actor, $case) || $case->kind !== 'report'
            || (int) $case->requester_user_id === (int) $target->id) return null;

        if ($case->target_type === 'conversation_thread') {
            $id = $this->reviewedPrivateReports($actor, collect([$case->id]))->get($case->id);
            if (!$id || !$case->events()->where('event', SupportReportEvidence::CAPTURE_EVENT)
                ->whereNotNull('metadata->encrypted_snapshot')->exists()) return null;
            $message = PrivateMessage::query()->where('thread_id', $case->target_id)->where('sender_user_id', $target->id)
                ->whereKey($id)->lockForUpdate()->first(['id', 'client_message_id']);
            if (!$message) return null;
            // No private body, excerpt, or dictionary fingerprint enters the ledger.
            return ['content_type' => 'private_message', 'content_id' => $message->id, 'published_evidence' => false,
                'fingerprint' => $this->content->fingerprint(['reviewed_message', (int) $target->id, (int) $message->id])];
        }

        $type = self::PUBLIC_TARGETS[$case->target_type] ?? null;
        $snapshot = SupportReportEvidence::reviewSnapshot($case);
        if (!$type || !$snapshot || ($snapshot['type'] ?? null) !== $case->target_type) return null;
        $id = $type === 'video' ? $case->listing_video_id : $case->target_id;
        if (!$id) return null;
        $published = $this->publishedFields($type, $id, (int) $target->id);
        $reviewed = match ($type) {
            'listing' => $snapshot['listing'] ?? null,
            'image' => isset($snapshot['image']['fingerprint']) ? ['fingerprint' => $snapshot['image']['fingerprint']] : null,
            'video' => isset($snapshot['video']['attempt']) ? ['attempt' => $snapshot['video']['attempt']] : null,
            'comment' => array_key_exists('body', $snapshot) ? ['body' => $snapshot['body']] : null,
            'rating' => array_key_exists('body', $snapshot) && isset($snapshot['rating'])
                ? ['body' => $snapshot['body'], 'rating' => $snapshot['rating']] : null,
        };
        if ($published === null || $reviewed === null) return null;
        $fingerprint = $this->content->fingerprint($published);
        if (!hash_equals($fingerprint, $this->content->fingerprint($reviewed))) return null;

        return [
            'content_type' => $type, 'content_id' => $id, 'published_evidence' => true,
            'content_fingerprint' => $fingerprint,
            'fingerprint' => $this->content->fingerprint(['published_occurrence', (int) $target->id, $type, $id, $published]),
        ];
    }

    public function recordSupportReview(User $actor, User $target, SupportCase $case, SupportTaskEvent $decision, array $evidence, string $severity, ?SupportModerationAction $action = null): ModerationViolation
    {
        $violation = $this->record((int) $target->id, (int) $actor->id, $severity, $evidence + [
            'source_type' => 'support_report', 'source_id' => $decision->id, 'support_case_id' => $case->id,
            'support_action_id' => $action?->id, 'policy_version' => self::currentUgcVersion(),
        ]);
        $action?->forceFill(['verified_violation_id' => $violation->id])->save();

        return $violation;
    }

    /** Called inside the enforcement account transaction before a temporary item hide. */
    public function matchesPublishedContent(ModerationViolation $violation): bool
    {
        if (!$violation->published_evidence || !$violation->content_fingerprint || !$violation->content_id) return false;
        $fields = $this->publishedFields($violation->content_type, $violation->content_id, (int) $violation->user_id);

        return $fields !== null && hash_equals($violation->content_fingerprint, $this->content->fingerprint($fields));
    }

    /** Different confirmed occurrences drive streaks and scoring, including in weak-network retry flows. */
    public function behaviorFor(int $userId): array
    {
        $counts = ModerationViolation::query()->where('user_id', $userId)->countable()
            ->groupBy('content_type')->selectRaw('content_type, count(*) as confirmed_count')->pluck('confirmed_count', 'content_type')
            ->map(fn ($count): int => (int) $count)->all();

        return ['confirmed_by_type' => (object) $counts, 'repeated_confirmed' => array_sum($counts) >= 2];
    }

    public function void(ModerationViolation $violation, User $reviewer, ?SupportCase $appeal = null): void
    {
        if ($violation->voided_at !== null) return;
        abort_if((int) $violation->confirmed_by_user_id === (int) $reviewer->id && $appeal !== null, 403, 'يُراجع الاعتراض موظف مخوّل آخر.');
        $violation->forceFill([
            'voided_at' => now(), 'voided_by_user_id' => $reviewer->id,
            'appeal_case_id' => $appeal?->id, 'void_reason' => $appeal ? 'appeal_accepted' : 'staff_reversal',
            'enforcement_review_pending_at' => now(),
        ])->save();
        $this->reconcileAfterCommit((int) $violation->user_id);
    }

    private function publishedFields(string $type, string|int $id, int $userId): ?array
    {
        if ($type === 'listing') {
            $item = Property::query()->where('user_id', $userId)->lockForUpdate()->find($id);
            return $item?->only(self::LISTING_FIELDS);
        }
        if ($type === 'image') {
            $image = PropertyImage::query()->whereIn('property_id', Property::query()->where('user_id', $userId)->select('id'))
                ->lockForUpdate()->find($id);
            return $image ? ['fingerprint' => app(ListingWorkflowService::class)->mediaFingerprint($image)] : null;
        }
        if ($type === 'video') {
            $video = ListingVideo::query()->where('actor_id', $userId)->where('active', true)->lockForUpdate()->find($id);
            return $video ? ['attempt' => $video->attempt] : null;
        }
        if ($type === 'comment') {
            $comment = ListingComment::query()->where('author_user_id', $userId)->where('status', '!=', 'deleted')->lockForUpdate()->find($id);
            return $comment ? ['body' => $comment->body] : null;
        }
        if ($type === 'rating') {
            $rating = AdvertiserRating::query()->where('rater_user_id', $userId)->lockForUpdate()->find($id);
            return $rating ? ['body' => $rating->comment, 'rating' => $rating->rating] : null;
        }

        return null;
    }

    private function record(int $userId, int $reviewerId, string $severity, array $facts): ModerationViolation
    {
        if (!in_array($severity, self::SEVERITIES, true)) throw new \InvalidArgumentException('Unknown violation severity.');
        $policy = $this->policy->current(lock: true);
        $rule = $policy?->rules['severities'][$severity] ?? null;
        $schedule = $rule && ((int) $rule['points']) > 0 && $this->policy->armed($policy);
        $row = ModerationViolation::query()->firstOrCreate(['fingerprint' => $facts['fingerprint']], $facts + [
            'user_id' => $userId, 'confirmed_by_user_id' => $reviewerId, 'severity' => $severity,
            'rules_version' => $policy?->rules_revision, 'points' => $rule['points'] ?? 0,
            'confirmed_at' => now(), 'expires_at' => $rule ? now()->addDays($rule['valid_days']) : null,
            'enforcement_checked_at' => $schedule ? null : now(),
        ]);
        if ($row->wasRecentlyCreated && $schedule) {
            $this->reconcileAfterCommit($userId, (int) $row->id);
        }

        return $row;
    }

    private function reconcileAfterCommit(int $userId, ?int $violationId = null): void
    {
        DB::afterCommit(static function () use ($userId, $violationId): void {
            try {
                app(PenaltyEnforcement::class)->reconcile($userId, $violationId);
            } catch (\Throwable $failure) {
                // A worker can retry the durable entry. Do not log evidence or request data.
                Log::warning('Moderation reconciliation deferred', ['violation_id' => $violationId, 'error' => $failure::class]);
            }
        });
    }
}
