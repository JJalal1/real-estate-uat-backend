<?php

namespace App\Services\ContentModeration;

use App\Models\ListingVideo;
use App\Models\ModerationEnforcementSanction;
use App\Models\ModerationViolation;
use App\Models\PropertyImage;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\CloudEventOutbox;
use App\Services\PropertyDiscoveryFilterService;
use App\Services\UserNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PenaltyEnforcement
{
    public const DEADLINE_EVENT = 'moderation.deadline';

    private const SCOPES = [
        'warning' => 'warning',
        'restrict_comments' => 'comments',
        'restrict_messages' => 'messaging',
        'restrict_publication' => 'publication',
        'suspend_account' => 'account',
    ];

    private const TITLES = [
        'warning' => 'تنبيه بشأن قواعد المحتوى',
        'hide_content' => 'أُخفي محتوى مؤقتًا',
        'restrict_comments' => 'قُيّد التعليق والتقييم مؤقتًا',
        'restrict_messages' => 'قُيّدت المراسلة مؤقتًا',
        'restrict_publication' => 'قُيّد نشر الإعلانات مؤقتًا',
        'suspend_account' => 'أُوقف الحساب مؤقتًا',
    ];

    public function __construct(
        private readonly EnforcementPolicy $policy,
        private readonly ViolationLedger $ledger,
        private readonly UserNotificationService $notifications,
    ) {}

    public function reconcile(int $userId, ?int $violationId = null): void
    {
        DB::transaction(function () use ($userId, $violationId): void {
            $user = User::query()->lockForUpdate()->find($userId, ['id', 'account_status', 'phone_verified_at', 'email_verified_at', 'is_platform_owner']);
            if (!$user) return;

            $this->settleExisting($user);
            if ($violationId === null) return;

            $trigger = ModerationViolation::query()->where('user_id', $userId)->lockForUpdate()->find($violationId);
            if (!$trigger || $trigger->enforcement_checked_at) return;

            $policy = $this->policy->current(lock: true);
            if ($this->canEnforce($user) && $this->policy->armed($policy)
                && $policy && (int) $trigger->rules_version === (int) $policy->rules_revision
                && $trigger->points > 0 && !$trigger->voided_at && $trigger->expires_at?->isFuture()
                && $trigger->confirmed_by_user_id) {
                $basis = $this->activePoints($userId)->where('rules_version', $policy->rules_revision)
                    ->where('id', '<=', $trigger->id)->orderBy('id')->get(['id', 'points', 'expires_at']);
                foreach ($policy->rules['actions'] as $action => $rule) {
                    if (($rule['enabled'] ?? false) && $basis->sum('points') >= $rule['threshold']) {
                        $this->apply($user, $trigger, $basis, (int) $policy->revision, $action, $rule);
                    }
                }
            }
            $trigger->forceFill(['enforcement_checked_at' => now()])->save();
        }, 3);
    }

    public function sweep(int $limit = 100): array
    {
        $due = ModerationEnforcementSanction::query()->whereNull('ended_at')
            ->where(function ($query): void {
                $query->where('expires_at', '<=', now())
                    ->orWhere('basis_expires_at', '<=', now())
                    ->orWhereHas('decision', fn ($decision) => $decision->whereNotNull('lifted_at'))
                    ->orWhereHas('violation', fn ($violation) => $violation->whereNotNull('voided_at'))
                    ->orWhereHas('user', fn ($user) => $user->where('account_status', User::STATUS_DELETED));
            })
            ->orderBy('expires_at')->orderBy('id')->limit($limit)->pluck('user_id')->unique();

        // A reversal can affect a threshold even when its trigger is a different violation.
        $recentlyChanged = ModerationViolation::query()->whereNotNull('enforcement_review_pending_at')
            ->oldest('enforcement_review_pending_at')->limit($limit)->pluck('user_id');

        foreach ($due->merge($recentlyChanged)->unique() as $userId) {
            $this->reconcile((int) $userId);
        }

        $pending = ModerationViolation::query()->whereNull('enforcement_checked_at')
            ->where('points', '>', 0)->orderBy('id')->limit($limit)->get(['id', 'user_id']);
        foreach ($pending as $entry) {
            $this->reconcile((int) $entry->user_id, (int) $entry->id);
        }

        return ['reviewed_accounts' => $due->merge($recentlyChanged)->unique()->count(), 'reviewed_violations' => $pending->count()];
    }

    public function reconcileDeadline(int $sanctionId): void
    {
        $row = ModerationEnforcementSanction::query()->whereNull('ended_at')->find($sanctionId, ['id', 'user_id']);
        if ($row) $this->reconcile((int) $row->user_id);
    }

    private function canEnforce(User $user): bool
    {
        if ($user->account_status !== User::STATUS_ACTIVE || !$user->hasVerifiedContact() || $user->is_platform_owner
            || array_intersect($user->roleKeys(), ['super_admin', 'support_manager', 'support_agent'])) return false;

        $configuredIds = config('content_moderation.synthetic_user_ids', '');
        $ids = is_array($configuredIds) ? $configuredIds : explode(',', (string) $configuredIds);

        return match (config('content_moderation.enforcement_mode')) {
            'isolated' => app()->environment('local', 'testing')
                && in_array((string) $user->id, array_map(fn ($id): string => trim((string) $id), $ids), true),
            'approved_live' => true,
            default => false,
        };
    }

    private function activePoints(int $userId): \Illuminate\Database\Eloquent\Builder
    {
        return ModerationViolation::query()->where('user_id', $userId)->countable();
    }

    private function settleExisting(User $user): void
    {
        $rows = ModerationEnforcementSanction::query()->where('user_id', $user->id)
            ->whereNull('ended_at')->lockForUpdate()->get(['id', 'user_id', 'violation_id', 'support_moderation_action_id',
                'threshold', 'basis_violation_ids', 'expires_at', 'basis_expires_at']);

        foreach ($rows as $row) {
            $decision = $row->decision()->lockForUpdate()->firstOrFail(['id', 'scope', 'property_id', 'expires_at', 'lifted_at']);
            $trigger = $row->violation()->first(['id', 'voided_at']);
            $basis = $this->activePoints((int) $user->id)->whereIn('id', $row->basis_violation_ids)
                ->get(['points', 'expires_at']);
            $reason = match (true) {
                $decision->lifted_at !== null => 'review_lifted',
                $user->account_status === User::STATUS_DELETED => 'account_erased',
                $trigger?->voided_at !== null => 'appeal_reversed',
                $row->expires_at->lte(now()) => 'expired',
                $basis->sum('points') < $row->threshold => 'basis_ended',
                default => null,
            };
            if ($reason === null) {
                $row->basis_expires_at = $basis->min('expires_at');
                if ($row->isDirty('basis_expires_at')) {
                    $row->save();
                    $this->queueDeadline($row);
                }
                continue;
            }

            $row->forceFill(['ended_at' => now(), 'end_reason' => $reason])->save();
            if ($decision->lifted_at) continue;

            $decision->forceFill([
                'lifted_at' => now(), 'lifted_automatically' => true,
                'lift_reason' => match ($reason) {
                    'appeal_reversed' => 'رُفع الإجراء بعد إلغاء المخالفة في المراجعة.',
                    'basis_ended' => 'رُفع الإجراء بعد انتهاء أو تصحيح أساس النقاط.',
                    'account_erased' => 'انتهى الإجراء بعد حذف الحساب.',
                    default => 'انتهت مدة الإجراء.',
                },
            ])->save();
            if ($reason !== 'account_erased') {
                $this->notify($user, $decision, SupportModerationAction::LIFT_NOTICE_TITLE);
            }
        }

        ModerationViolation::query()->where('user_id', $user->id)->whereNotNull('enforcement_review_pending_at')
            ->update(['enforcement_review_pending_at' => null]);
    }

    private function apply(User $user, ModerationViolation $trigger, Collection $basis, int $revision, string $action, array $rule): void
    {
        $hours = (int) $rule['duration_hours'];
        if (!isset(self::TITLES[$action]) || ($action !== 'warning' && $hours <= 0)) return;

        $item = $action === 'hide_content' ? $this->publishedTarget($trigger) : ['scope' => self::SCOPES[$action]];
        if ($item === null) return;

        if ($action === 'warning') {
            if ($basis->sum('points') - $trigger->points >= $rule['threshold']) return;
        } elseif ($user->moderationActions()->where($item)->where('restriction_kind', SupportModerationAction::AUTOMATIC_KIND)->effective()->exists()) {
            // Do not extend an existing decision or duplicate its effect.
            return;
        }

        $now = now();
        $until = $action === 'warning' ? $trigger->expires_at : $now->copy()->addHours($hours);
        $decision = SupportModerationAction::query()->create($item + [
            'actor_user_id' => $trigger->confirmed_by_user_id,
            'user_id' => $user->id, 'restriction_kind' => SupportModerationAction::AUTOMATIC_KIND,
            'expires_at' => $until,
            'reason' => 'إجراء مؤقت استنادًا إلى مخالفات مثبتة في مراجعة مخوّلة. يمكنك طلب مراجعة القرار.',
        ]);
        $sanction = ModerationEnforcementSanction::query()->create([
            'user_id' => $user->id, 'violation_id' => $trigger->id, 'support_moderation_action_id' => $decision->id,
            'policy_revision' => $revision, 'action' => $action, 'threshold' => $rule['threshold'],
            'basis_violation_ids' => $basis->pluck('id')->all(), 'started_at' => $now, 'expires_at' => $until,
            'basis_expires_at' => $basis->min('expires_at'),
        ]);
        $this->notify($user, $decision, self::TITLES[$action]);
        $this->queueDeadline($sanction);
    }

    private function queueDeadline(ModerationEnforcementSanction $sanction): void
    {
        if (!config('cloud_events.moderation') || !config('cloud_events.dispatch')) return;

        $due = $sanction->expires_at->copy()->min($sanction->basis_expires_at);
        app(CloudEventOutbox::class)->record(self::DEADLINE_EVENT, $sanction->id.':'.$due->timestamp,
            ['sanction_id' => $sanction->id], $due);
    }

    private function publishedTarget(ModerationViolation $violation): ?array
    {
        if (!$this->ledger->matchesPublishedContent($violation)) return null;

        return match ($violation->content_type) {
            'listing' => ['scope' => 'listing', 'property_id' => $violation->content_id],
            'comment' => ['scope' => 'comment', 'listing_comment_id' => $violation->content_id],
            'rating' => ['scope' => 'rating', 'advertiser_rating_id' => $violation->content_id],
            'image' => ['scope' => 'image', 'property_image_id' => $violation->content_id,
                'property_id' => PropertyImage::query()->whereKey($violation->content_id)->value('property_id')],
            'video' => ['scope' => 'video', 'listing_video_id' => $violation->content_id,
                'property_id' => ListingVideo::query()->whereKey($violation->content_id)->value('property_id')],
            default => null,
        };
    }

    private function notify(User $user, SupportModerationAction $decision, string $title): void
    {
        if (in_array($decision->scope, ['listing', 'image', 'video', 'account'], true)) {
            PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        }
        $this->notifications->create($user->id, 'support_moderation', $title,
            'افتح الإشعار لقراءة القرار وخيارات المراجعة.', 'support_moderation', $decision->id, [
                'scope' => $decision->scope, 'property_id' => $decision->property_id,
                'expires_at' => $decision->expires_at?->toIso8601String(), 'automatic' => true,
            ]);
    }
}
