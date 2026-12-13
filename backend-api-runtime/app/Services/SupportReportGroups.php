<?php

namespace App\Services;

use App\Models\AdvertiserRating;
use App\Models\ConversationReport;
use App\Models\ListingComment;
use App\Models\ListingVideo;
use App\Models\MessageThread;
use App\Models\ModerationEnforcementSanction;
use App\Models\ModerationViolation;
use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\SupportCase;
use App\Models\SupportModerationAction;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use App\Models\SupportTaskEvent;
use App\Models\User;
use App\Services\ContentModeration\ViolationLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SupportReportGroups
{
    public const PRIORITY_ESCALATION_ACCOUNTS = 6;

    private const CRITICAL_REASONS = ['child_safety', 'dangerous_content'];
    private const SERIOUS_REASONS = ['fraud', 'scam', 'impersonation', 'suspicious_documents', 'extortion', 'threat'];
    private const SEVERITY_RANK = ['low' => 0, 'medium' => 1, 'high' => 2, 'critical' => 3];

    private const FEEDBACK_TARGETS = ['comment', 'rating'];

    public function __construct(
        private readonly SupportTaskService $tasks,
        private readonly SupportCaseService $cases,
        private readonly SupportCaseFiles $files,
        private readonly SupportReportDecisions $targets,
        private readonly AuditLogService $audit,
        private readonly UserNotificationService $notifications,
    ) {}

    public function backfill(SupportCase $case): bool
    {
        $targetId = $this->targets->reportedUserId($case);
        if ($targetId === null || $targetId === (int) $case->requester_user_id) return false;

        return DB::transaction(function () use ($case, $targetId): bool {
            $target = User::query()->lockForUpdate()->find($targetId);
            $case = SupportCase::query()->find($case->id);
            if (!$target || !$case || $case->report_group_id !== null
                || !in_array($case->status, SupportCaseService::ACTIVE_STATUSES, true)
                || $this->targets->reportedUserId($case) !== $targetId) return false;
            $this->register($case, $target, false);

            return true;
        }, 3);
    }

    public function backfillGroup(SupportReportGroup $group): bool
    {
        return DB::transaction(function () use ($group): bool {
            $target = User::query()->lockForUpdate()->find($group->reported_user_id);
            $group = SupportReportGroup::query()->whereNull('closed_at')->lockForUpdate()->find($group->id);
            if (!$target || !$group || $this->taskQuery($group)->exists() || !$group->reports()->exists()) return false;
            $this->routeGroup($group, $target, false);

            return true;
        }, 3);
    }

    // Intake locks the reported account before checking duplicates and calling this method.
    public function register(SupportCase $case, User $target, bool $notify = true): void
    {
        $group = SupportReportGroup::query()->where('reported_user_id', $target->id)
            ->whereNull('closed_at')->lockForUpdate()->first()
            ?? SupportReportGroup::query()->create(['reported_user_id' => $target->id]);
        $context = $case->context_property_id;
        if ($context === null && $case->target_type === 'conversation_thread') {
            $context = MessageThread::query()->whereKey($case->target_id)->value('property_id');
        }
        $case->forceFill(['report_group_id' => $group->id, 'context_property_id' => $context])->save();

        $this->routeGroup($group, $target, $notify);
    }

    private function taskQuery(SupportReportGroup $group): \Illuminate\Database\Eloquent\Builder
    {
        return SupportTask::query()->where('source_type', 'report')->where('source_id', $group->id);
    }

    public function flagOverdue(int $limit = 100): int
    {
        $due = now();
        $candidates = SupportTask::query()->where('source_type', 'report')
            ->whereIn('status', SupportTaskService::ACTIVE_STATUSES)->where('sla_due_at', '<=', $due)
            ->whereNull('metadata->report_sla_overdue_at')->orderBy('sla_due_at')->orderBy('id')->limit($limit)->pluck('id');
        $flagged = 0;
        foreach ($candidates as $id) {
            $flagged += DB::transaction(function () use ($id, $due): int {
                $task = SupportTask::query()->lockForUpdate()->find($id);
                if (!$task || !$task->isActive() || !$task->sla_due_at?->lte($due)
                    || !empty($task->metadata['report_sla_overdue_at'])) return 0;
                $task->forceFill([
                    'priority' => 'urgent',
                    'metadata' => array_merge($task->metadata ?? [], ['report_sla_overdue_at' => $due->toIso8601String()]),
                ])->save();
                SupportTaskEvent::query()->create([
                    'support_task_id' => $task->id, 'event' => 'report_sla_overdue',
                    'from_status' => $task->status, 'to_status' => $task->status,
                    'metadata' => ['sla_due_at' => $task->sla_due_at->toIso8601String()], 'created_at' => $due,
                ]);

                return 1;
            }, 3);
        }

        return $flagged;
    }

    private function routeGroup(SupportReportGroup $group, User $target, bool $notify): void
    {
        $reporters = $group->reports()->whereNotNull('requester_user_id')->distinct()->count('requester_user_id');
        $criticalReasons = array_unique([...self::CRITICAL_REASONS, ...config('ugc_policy.immediate_review_reasons', [])]);
        $firstReport = $group->reports()->oldest('created_at')->oldest('id')->firstOrFail(['id', 'created_at']);
        $criticalReport = $group->reports()->whereIn('reason_code', $criticalReasons)
            ->oldest('created_at')->oldest('id')->first(['id', 'created_at']);
        $seriousReport = $group->reports()->whereIn('reason_code', self::SERIOUS_REASONS)
            ->oldest('created_at')->oldest('id')->first(['id', 'created_at']);
        $severity = $criticalReport ? 'critical' : ($seriousReport ? 'high' : 'medium');
        $urgent = $severity !== 'medium' || $reporters >= self::PRIORITY_ESCALATION_ACCOUNTS;
        $task = $this->taskQuery($group)->lockForUpdate()->first();
        $due = $firstReport->created_at->copy()->addHours(48);
        $seriousDue = $seriousReport?->created_at?->copy()->addHours(24);
        $criticalDue = $criticalReport?->created_at;
        foreach ([$seriousDue, $criticalDue, $task?->sla_due_at] as $earlierDue) {
            if ($earlierDue?->lt($due)) $due = $earlierDue;
        }
        $task ??= new SupportTask([
            'source_type' => 'report', 'source_id' => $group->id, 'source_reference' => 'R-'.$group->id,
            'subject' => 'بلاغات عن حساب', 'status' => 'new',
            'priority' => $urgent ? 'urgent' : 'normal', 'severity' => $severity,
            'support_team_id' => app(SupportTeamRoutingService::class)->fallbackTeamId(),
        ]);
        if ($urgent) $task->priority = 'urgent';
        if (($severity !== 'medium' || empty($task->metadata['manual_classification']))
            && self::SEVERITY_RANK[$severity] > (self::SEVERITY_RANK[$task->severity] ?? -1)) $task->severity = $severity;
        $task->forceFill([
            'sla_due_at' => $due,
            'last_activity_at' => now(),
            'metadata' => array_merge($task->metadata ?? [], [
                'reported_user_id' => $target->id, 'distinct_reporters' => $reporters,
                'total_reports' => $group->reports()->count(), 'first_report_at' => $firstReport->created_at->toIso8601String(),
            ]),
        ])->save();
        if ($notify && $criticalReport) $this->tasks->notifyCriticalReportManagers($task);
    }

    public function detail(User $actor, SupportTask $task, Request $request): array
    {
        $group = $this->groupFor($task);
        $this->assertReview($actor, $task);
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'type' => ['nullable', Rule::in(['listing', 'listing_image', 'listing_video', 'advertiser', 'conversation_thread', 'comment', 'rating', 'feedback'])],
        ]);
        $target = User::query()->with('accountVerificationProfile')->findOrFail($group->reported_user_id);
        $type = $input['type'] ?? null;
        // The listing community submits advertiser reports with property context.
        // Keep that classification if the listing is later deleted.
        $feedback = fn ($query) => $query->whereIn('target_type', self::FEEDBACK_TARGETS)
            ->orWhere(fn ($account) => $account->where('target_type', 'advertiser')
                ->where(fn ($context) => $context->whereNotNull('context_property_id')
                    ->orWhereHas('events', fn ($event) => $event
                        ->where('event', SupportReportEvidence::CAPTURE_EVENT)
                        ->whereNotNull('metadata->property_id'))));
        $page = $group->reports()
            ->when($type === 'feedback', fn ($query) => $query->where($feedback))
            ->when($type === 'listing', fn ($query) => $query->whereIn('target_type', ['listing', 'listing_image', 'listing_video']))
            ->when($type !== null && !in_array($type, ['feedback', 'listing'], true), fn ($query) => $query->where('target_type', $type))
            ->orderBy('target_type')
            ->orderByRaw("CASE WHEN target_type = 'listing' THEN target_id ELSE context_property_id END")
            ->orderBy('id')->paginate(30, [
                'id', 'target_type', 'target_id', 'context_property_id', 'listing_video_id', 'requester_user_id',
                'requester_name_snapshot', 'reason_code', 'description', 'created_at',
                'report_contacted_at', 'assigned_to_user_id',
            ]);
        $reports = collect($page->items());
        $evidence = SupportReportEvidence::reviewSnapshots($reports);
        $canModerateContent = $actor->hasPermission('content.moderate');
        $contributionStatuses = [];
        foreach (['comment' => ListingComment::class, 'rating' => AdvertiserRating::class] as $type => $model) {
            $ids = $reports->where('target_type', $type)->pluck('target_id');
            if ($canModerateContent && $ids->isNotEmpty()) {
                $contributionStatuses[$type] = $model::query()->whereIn('id', $ids)->pluck('status', 'id');
            }
        }
        $listingIds = $reports->map(fn (SupportCase $case) => $case->target_type === 'listing' ? $case->target_id : $case->context_property_id)->filter();
        $actions = SupportModerationAction::query()->where('task_id', $task->id)->latest('id')->get();
        $listings = Property::query()->whereIn('id', $listingIds->merge($actions->pluck('property_id'))->filter()->unique())
            ->get(['id', 'title', 'status', 'user_id'])->keyBy('id');
        $moderationHistory = $actions->isNotEmpty() ? $this->moderationHistory($task->id) : [];
        $messageIds = DB::table('support_case_messages')->whereIn('support_case_id', $reports->pluck('id'))
            ->where('actor_role', 'requester')->groupBy('support_case_id')
            ->selectRaw('MIN(id) as message_id, support_case_id')->pluck('message_id', 'support_case_id');
        $files = $this->files->forMessages($messageIds->values()->all());
        $threads = ConversationReport::query()->whereIn('support_case_id', $reports->pluck('id'))->pluck('id', 'support_case_id');
        $violations = app(ViolationLedger::class);
        $canConfirm = $task->isActive() && $group->closed_at === null && !$this->protected($actor, $target);
        $reviewedMessages = $violations->reviewedPrivateReports($actor, $canConfirm
            ? $reports->where('target_type', 'conversation_thread')->pluck('id') : collect());
        $this->audit->record($actor, 'support.report_group_opened', $task, ['group_id' => $group->id], $request, $target->id);

        return [
            'target' => [
                'id' => $target->id, 'name' => $target->name,
                'status' => $target->supportAccountRestriction() ? 'restricted' : $target->account_status,
                'governorate' => app(BrokerRankingService::class)->publicIdentity($target)['governorate'],
                'verified' => $target->hasApprovedVerificationProfile(),
            ],
            'status' => $task->status,
            'distinct_reporters' => $group->reports()->whereNotNull('requester_user_id')->distinct()->count('requester_user_id'),
            'total_reports' => $type === null ? $page->total() : $group->reports()->count(),
            'report_counts' => [
                'listing' => $group->reports()->whereIn('target_type', ['listing', 'listing_image', 'listing_video'])->count(),
                'listing_image' => $group->reports()->where('target_type', 'listing_image')->count(),
                'feedback' => $group->reports()->where($feedback)->count(),
            ],
            'filtered_total' => $page->total(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'permissions' => [
                'decide' => $task->isActive(),
                'contact' => $task->isActive(),
                'listing' => $this->canModerate($actor, 'listing') && !$this->protected($actor, $target),
                'image' => $this->canModerate($actor, 'image') && !$this->protected($actor, $target),
                'video' => $this->canModerate($actor, 'video') && !$this->protected($actor, $target),
                'content' => $canModerateContent,
                'account' => $this->canModerate($actor, 'account') && !$this->protected($actor, $target),
                'conversation' => $actor->hasPermission('conversations.review_private'),
            ],
            'reports' => $reports->map(function (SupportCase $case) use ($actor, $target, $listings, $messageIds, $files, $threads, $evidence, $contributionStatuses, $violations, $canConfirm, $reviewedMessages): array {
                $property = $listings->get($case->target_type === 'listing' ? $case->target_id : $case->context_property_id);
                $snapshot = $evidence->get($case->id);
                return [
                    'id' => $case->id, 'type' => $case->target_type,
                    'image_id' => $case->target_type === 'listing_image' ? $case->target_id : null,
                    'video_id' => $case->listing_video_id,
                    'content_status' => ($contributionStatuses[$case->target_type] ?? null)?->get($case->target_id),
                    'context_property_id' => $case->context_property_id ?? ($snapshot['property_id'] ?? null),
                    'reporter_id' => $case->requester_user_id, 'reporter_name' => $case->requester_name_snapshot,
                    'reason' => $case->reason_code, 'details' => $case->description,
                    'created_at' => $case->created_at?->toIso8601String(),
                    'evidence' => $snapshot,
                    'property' => $property ? [
                        'id' => $property->id, 'title' => $property->title, 'status' => $property->status,
                        'belongs_to_target' => (int) $property->user_id === (int) $target->id,
                    ] : null,
                    'conversation_report_id' => $threads[$case->id] ?? null,
                    'can_confirm_violation' => $canConfirm && $violations->canReviewReport($actor, $case)
                        && ($snapshot !== null || $reviewedMessages->has($case->id)),
                    'contacted' => $case->report_contacted_at !== null,
                    'can_open_chat' => $case->report_contacted_at !== null && (
                        (int) $case->assigned_to_user_id === (int) $actor->id || $actor->is_platform_owner || $actor->hasRole('super_admin')
                    ),
                    'files' => $files[$messageIds[$case->id] ?? 0] ?? [],
                ];
            })->values(),
            'actions' => $actions->map(fn (SupportModerationAction $action) => [
                'id' => $action->id, 'scope' => $action->scope, 'property_id' => $action->property_id, 'reason' => $action->reason,
                'image_id' => $action->property_image_id,
                'video_id' => $action->listing_video_id,
                'property_title' => $moderationHistory[$action->id]['property_title'] ?? $listings->get($action->property_id)?->title,
                'created_at' => $action->created_at?->toIso8601String(),
                'expires_at' => $action->expires_at?->toIso8601String(), 'lifted_at' => $action->lifted_at?->toIso8601String(),
                'lift_reason' => $moderationHistory[$action->id]['lift_reason'] ?? null,
                'effective' => $action->lifted_at === null && (!$action->expires_at || $action->expires_at->isFuture()),
            ]),
        ];
    }

    public function contact(User $actor, SupportTask $task, SupportCase $case, string $body, string $key, Request $request): SupportCase
    {
        $group = $this->groupFor($task);
        abort_unless((int) $case->report_group_id === (int) $group->id, 404);

        return DB::transaction(function () use ($actor, $task, $case, $body, $key, $request): SupportCase {
            $task = SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertReview($actor, $task);
            $case = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            if ($this->cases->sentMessage($case, $actor, $key, $body)) return $case;
            if (!$task->isActive()) throw new ConflictHttpException('مراجعة البلاغات مغلقة.');
            abort_unless($case->requester_user_id && User::query()->whereKey($case->requester_user_id)
                ->where('account_status', '<>', User::STATUS_DELETED)->exists(), 404);
            if (!$case->report_contacted_at) {
                $case->forceFill([
                    'report_contacted_at' => now(), 'status' => 'in_progress', 'resolved_at' => null,
                    'assigned_to_user_id' => $actor->id, 'assigned_to_name_snapshot' => $actor->name,
                    'escalated_at' => null, 'escalation_level' => 0,
                    'sla_due_at' => now()->addHours((int) app(PlatformSettingsService::class)->get('support.sla_hours', 48)),
                ])->save();
                $this->audit->record($actor, 'support.reporter_contacted', $task, ['case_id' => $case->id], $request, $case->requester_user_id);
            } else {
                $this->tasks->assertCaseAccess($actor, $case);
            }

            return $this->cases->staffReply($actor, $case, $body, $request, $key);
        }, 3);
    }

    public function decide(User $actor, SupportTask $task, array $decision, Request $request): void
    {
        $group = $this->groupFor($task);
        DB::transaction(function () use ($actor, $task, $group, $decision, $request): void {
            $target = User::query()->lockForUpdate()->findOrFail($group->reported_user_id);
            $group = SupportReportGroup::query()->lockForUpdate()->findOrFail($group->id);
            $task = SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertReview($actor, $task);
            $action = $decision['action'];
            $reason = trim($decision['reason']);
            if (SupportTaskEvent::query()->where('support_task_id', $task->id)->where('event', 'report_group_decision')
                ->where('actor_user_id', $actor->id)->where('metadata->client_key', $decision['client_key'])->exists()) return;
            if ($action === 'lift') {
                $existing = SupportModerationAction::query()->where('task_id', $task->id)
                    ->lockForUpdate()->findOrFail($decision['moderation_id'] ?? null);
                $this->assertModeration($actor, $target, $existing->scope);
                if ($existing->lifted_at !== null) return;
                $this->liftAction($actor, $target, $existing, $reason);
                $this->recordDecision($actor, $task, $action, $reason, $decision['client_key'], $request, $existing->id);
                return;
            }
            if ($group->closed_at !== null || !$task->isActive()) throw new ConflictHttpException('مراجعة البلاغات مغلقة.');
            $ledger = app(ViolationLedger::class);
            if ($action === 'confirm_violation') {
                $case = $group->reports()->findOrFail($decision['case_id']);
                abort_unless(!$this->protected($actor, $target) && $ledger->canReviewReport($actor, $case), 403);
                $evidence = $ledger->evidenceFor($actor, $target, $case);
                abort_unless($evidence !== null, 409, 'يتطلب تثبيت المخالفة دليلاً مطابقًا ومصرحًا بمراجعته.');
                $event = $this->recordDecision($actor, $task, $action, $reason, $decision['client_key'], $request,
                    null, case: $case, severity: $decision['severity']);
                $ledger->recordSupportReview($actor, $target, $case, $event, $evidence, $decision['severity']);
                return;
            }
            $moderation = null;
            $case = null;
            $evidence = null;
            $propertyTitle = null;
            if (!in_array($action, ['resolve', 'dismiss'], true)) {
                $scope = match (true) {
                    $action === 'hide_image' => 'image',
                    $action === 'hide_video' => 'video',
                    str_ends_with($action, '_listing') => 'listing',
                    default => 'account',
                };
                $this->assertModeration($actor, $target, $scope);
                $expiry = str_starts_with($action, 'suspend_') ? $decision['expires_at'] : null;
                if ($expiry !== null && !$expiry->isFuture()) {
                    throw ValidationException::withMessages(['expires_at' => 'يجب أن ينتهي الإيقاف في وقت لاحق.']);
                }
                $property = null;
                $image = null;
                $video = null;
                if ($scope === 'image') {
                    $case = $group->reports()->where('target_type', 'listing_image')->findOrFail($decision['case_id']);
                    $property = Property::query()->where('user_id', $target->id)->lockForUpdate()->findOrFail($case->context_property_id);
                    $image = $property->images()->lockForUpdate()->findOrFail($case->target_id);
                    abort_unless(SupportReportEvidence::matchesReportedImage($case, $image), 409, 'تغيّرت الصورة المشار إليها في البلاغ.');
                    $propertyTitle = $property->title;
                } elseif ($scope === 'video') {
                    $case = $group->reports()->where('target_type', 'listing_video')->findOrFail($decision['case_id']);
                    $property = Property::query()->where('user_id', $target->id)->lockForUpdate()->findOrFail($case->context_property_id);
                    $video = ListingVideo::query()->where('property_id', $property->id)
                        ->where('actor_id', $target->id)->where('active', true)->lockForUpdate()->findOrFail($case->listing_video_id);
                    $evidence = SupportReportEvidence::reviewSnapshot($case)['video'] ?? [];
                    abort_unless($video->attempt === ($evidence['attempt'] ?? null), 409, 'تغيّر الفيديو المشار إليه في البلاغ.');
                    $propertyTitle = $property->title;
                } elseif ($scope === 'listing') {
                    $property = Property::query()->where('user_id', $target->id)->lockForUpdate()->findOrFail($decision['property_id'] ?? null);
                    abort_unless($group->reports()->where(fn ($reported) => $reported
                        ->where(fn ($listing) => $listing->where('target_type', 'listing')->where('target_id', $property->id))
                        ->orWhere('context_property_id', $property->id))->exists(), 404);
                    $propertyTitle = $property->title;
                    $case = $group->reports()->where('target_type', 'listing')->where('target_id', $property->id)
                        ->when(isset($decision['case_id']), fn ($query) => $query->whereKey($decision['case_id']))->latest('id')->first();
                } elseif (isset($decision['case_id'])) {
                    $case = $group->reports()->findOrFail($decision['case_id']);
                }
                $evidence = $case ? $ledger->evidenceFor($actor, $target, $case) : null;
                $moderation = SupportModerationAction::query()->create([
                    'task_id' => $task->id, 'actor_user_id' => $actor->id, 'user_id' => $target->id,
                    'scope' => $scope, 'property_id' => $property?->id, 'property_image_id' => $image?->id, 'reason' => $reason,
                    'listing_video_id' => $video?->id,
                    'expires_at' => $expiry,
                ]);
                $title = match ($action) {
                    'ban_listing' => 'حُظر إعلانك',
                    'suspend_listing' => 'أُوقف إعلانك مؤقتًا',
                    'ban_account' => 'حُظر حسابك وأُخفيت إعلاناتك',
                    'suspend_account' => 'تم إيقاف حسابك مؤقتًا',
                    'hide_image' => 'أُخفيت صورة من إعلانك',
                    'hide_video' => 'أُخفي فيديو إعلانك',
                };
                $this->notify($target, $moderation, $title);
            }
            $event = $this->recordDecision($actor, $task, $action, $reason, $decision['client_key'], $request,
                $moderation?->id, $propertyTitle, $case, $evidence === null ? null : ($decision['severity'] ?? 'minor'));
            if ($moderation && $case && $evidence !== null) {
                $ledger->recordSupportReview($actor, $target, $case, $event, $evidence, $decision['severity'] ?? 'minor', $moderation);
            }
            if ($moderation) return;

            $dismissed = $action === 'dismiss';
            $caseStatus = $dismissed ? 'dismissed' : 'resolved';
            $status = $dismissed ? 'rejected' : 'completed';
            $group->forceFill(['closed_at' => now()])->save();
            $group->reports()->whereNull('report_contacted_at')->update(['status' => $caseStatus, 'resolved_at' => now()]);
            ConversationReport::query()->whereIn('support_case_id', $group->reports()->select('id'))->update([
                'status' => $caseStatus, 'resolved_by_user_id' => $actor->id, 'resolved_by_name_snapshot' => $actor->name,
                'resolution_note' => mb_strlen($reason) <= 1000 ? $reason : mb_substr($reason, 0, 999).'…',
                'resolved_at' => now(),
            ]);
            $task->forceFill([
                'status' => $status, 'completed_at' => now(), 'waiting_since' => null, 'last_activity_at' => now(),
                'metadata' => array_merge($task->metadata ?? [], ['resolution' => $caseStatus]),
            ])->save();
        }, 3);
    }

    public function reportedListing(User $actor, SupportTask $task, SupportCase $case): Property
    {
        $group = $this->groupFor($task);
        $this->assertReview($actor, $task);
        abort_unless((int) $case->report_group_id === (int) $group->id, 404);
        $propertyId = $case->target_type === 'listing' ? $case->target_id : $case->context_property_id;

        return Property::query()->findOrFail($propertyId);
    }

    public function assertEvidenceAccess(User $actor, SupportCase $case, ?SupportTask $task = null): void
    {
        abort_unless($case->kind === 'report' && $case->report_group_id, 404);
        $task ??= SupportTask::query()->where('source_type', 'report')->where('source_id', $case->report_group_id)->firstOrFail();
        abort_unless($task->source_type === 'report' && (int) $task->source_id === (int) $case->report_group_id, 404);
        $this->assertReview($actor, $task);
    }

    public function videoAppealReport(User $actor, SupportTask $task, SupportCase $appeal): ?SupportCase
    {
        if ($task->source_type !== 'support_ticket' || (int) $task->source_id !== (int) $appeal->id
            || $appeal->target_type !== 'moderation_appeal' || !$task->isActive()
            || !in_array($appeal->status, SupportCaseService::ACTIVE_STATUSES, true)
            || !$actor->hasPermission('support.handle_reports') || !$this->canModerate($actor, 'video')
            || !$task->claimed_at || (int) $task->assigned_to_user_id !== (int) $actor->id) return null;

        $action = SupportModerationAction::query()->where('scope', 'video')
            ->where('user_id', $appeal->requester_user_id)->find($appeal->target_id);
        if (!$action?->listing_video_id || (int) $action->actor_user_id === (int) $actor->id) return null;
        $target = User::find($action->user_id);
        if (!$target || $this->protected($actor, $target)) return null;
        $source = SupportTask::query()->where('source_type', 'report')->find($action->task_id);
        if (!$source) return null;

        return SupportCase::query()->where('kind', 'report')->where('target_type', 'listing_video')
            ->where('listing_video_id', $action->listing_video_id)
            ->where('report_group_id', $source->source_id)->oldest('id')->first();
    }

    public function privateAppealReport(User $actor, SupportTask $task, SupportCase $appeal): ?ConversationReport
    {
        if ($task->source_type !== 'support_ticket' || (int) $task->source_id !== (int) $appeal->id
            || $appeal->target_type !== 'moderation_appeal' || !$task->isActive()
            || !in_array($appeal->status, SupportCaseService::ACTIVE_STATUSES, true)
            || !$actor->hasPermission('support.handle_reports') || !$actor->hasPermission('conversations.review_private')
            || !$task->claimed_at || (int) $task->assigned_to_user_id !== (int) $actor->id) return null;

        $action = SupportModerationAction::query()->where('user_id', $appeal->requester_user_id)
            ->where('restriction_kind', SupportModerationAction::AUTOMATIC_KIND)->find($appeal->target_id);
        if (!$action || (int) $action->actor_user_id === (int) $actor->id) return null;
        $violation = $this->appealViolation($action, lock: false);
        if (!$violation || $violation->content_type !== 'private_message' || !$violation->support_case_id
            || (int) $violation->confirmed_by_user_id === (int) $actor->id) return null;
        $target = User::query()->find($action->user_id);
        if (!$target || $this->protected($actor, $target)) return null;
        $permission = $action->scope === 'warning' ? 'content.moderate' : 'support.moderate_reported_accounts';
        if (!$actor->hasPermission($permission)) return null;
        $evidence = SupportCase::query()->whereKey($violation->support_case_id)
            ->whereHas('events', fn ($event) => $event->where('event', SupportReportEvidence::CAPTURE_EVENT)
                ->whereNotNull('metadata->encrypted_snapshot'))->exists();
        if (!$evidence) return null;

        return ConversationReport::query()->where('support_case_id', $violation->support_case_id)
            ->where('reported_message_id', $violation->content_id)->first();
    }

    public function appealFor(SupportModerationAction $action): ?SupportCase
    {
        return SupportCase::query()->where('requester_user_id', $action->user_id)
            ->where('kind', 'support_ticket')->where('target_type', 'moderation_appeal')
            ->where('target_id', $action->id)->first();
    }

    public function appealOpen(SupportModerationAction $action): bool
    {
        $hours = filter_var(config('ugc_policy.appeal_window_hours'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($hours === false || $action->created_at?->copy()->addHours($hours)->isFuture() !== true) return false;
        if ($action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND) {
            // Finishing the restriction does not erase the underlying points or the right to challenge them.
            return ModerationEnforcementSanction::query()->where('support_moderation_action_id', $action->id)
                ->where('user_id', $action->user_id)->exists();
        }

        return !$action->lifted_at && in_array($action->scope, ['image', 'video', 'listing', 'account'], true)
            && SupportTask::query()->whereKey($action->task_id)->where('source_type', 'report')->exists();
    }

    public function requestAppeal(User $owner, SupportModerationAction $action, string $body, Request $request): SupportCase
    {
        return DB::transaction(function () use ($owner, $action, $body, $request): SupportCase {
            User::query()->lockForUpdate()->findOrFail($owner->id);
            $decision = SupportModerationAction::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($action->id);
            $appeal = $this->appealFor($decision);
            if ($appeal !== null) return $appeal;
            abort_unless($this->appealOpen($decision), 409, 'طلب المراجعة غير متاح لهذا القرار.');

            $appeal = $this->cases->create($owner, 'support_ticket', 'اعتراض على قرار المحتوى',
                $body, 'moderation_appeal', $action->id, 'moderation_appeal', 'normal', $request,
                channel: 'human', contextPropertyId: $action->property_id);
            $violation = $this->appealViolation($decision);
            if ($violation && !$violation->appeal_case_id) $violation->forceFill(['appeal_case_id' => $appeal->id])->save();

            return $appeal;
        }, 3);
    }

    public function decideAppeal(User $actor, SupportCase $case, array $input, Request $request): void
    {
        abort_unless($case->kind === 'support_ticket' && $case->target_type === 'moderation_appeal'
            && $case->reason_code === 'moderation_appeal', 404);
        $this->tasks->assertCaseAccess($actor, $case);
        DB::transaction(function () use ($actor, $case, $input, $request): void {
            $target = User::query()->lockForUpdate()->findOrFail($case->requester_user_id);
            $action = SupportModerationAction::query()->where('user_id', $target->id)->lockForUpdate()->findOrFail($case->target_id);
            $violation = $this->appealViolation($action);
            $this->assertAppealReviewer($actor, $target, $action, $violation);
            $appeal = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            $this->tasks->assertCaseAccess($actor, $appeal);
            $prior = $appeal->events()->where('event', 'moderation_appeal_decided')->first();
            if ($prior) {
                abort_unless((int) $prior->actor_user_id === (int) $actor->id
                    && ($prior->metadata['client_key'] ?? null) === $input['client_key']
                    && ($prior->metadata['decision'] ?? null) === $input['decision']
                    && ($prior->metadata['reason'] ?? null) === $input['reason'], 409);
                return;
            }
            abort_unless(in_array($appeal->status, SupportCaseService::ACTIVE_STATUSES, true), 409);
            if ($input['decision'] === 'lift') {
                if (!$action->lifted_at) $this->liftAction($actor, $target, $action, $input['reason']);
                if ($violation) app(ViolationLedger::class)->void($violation, $actor, $appeal);
            }
            $this->cases->setStatus($actor, $appeal, 'resolved', $request, $input['reason']);
            $appeal->events()->create([
                'actor_user_id' => $actor->id, 'actor_name_snapshot' => $actor->name,
                'event' => 'moderation_appeal_decided', 'from_status' => $appeal->status,
                'to_status' => 'resolved', 'metadata' => $input, 'created_at' => now(),
            ]);
            $this->audit->record($actor, 'support.moderation_appeal_decided', $appeal, [
                'moderation_id' => $action->id, 'decision' => $input['decision'],
            ], $request, $target->id);
        }, 3);
    }

    private function appealViolation(SupportModerationAction $action, bool $lock = true): ?ModerationViolation
    {
        $id = $action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND
            ? ModerationEnforcementSanction::query()->where('support_moderation_action_id', $action->id)
                ->where('user_id', $action->user_id)->value('violation_id')
            : $action->verified_violation_id;

        return $id ? ModerationViolation::query()->where('user_id', $action->user_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->find($id) : null;
    }

    private function assertAppealReviewer(User $actor, User $target, SupportModerationAction $action, ?ModerationViolation $violation): void
    {
        $automatic = $action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND;
        if ($automatic) {
            abort_unless($violation && !$this->protected($actor, $target) && $actor->hasPermission('support.handle_reports'), 403);
            $permission = match ($action->scope) {
                'listing', 'image', 'video' => 'listings.moderate',
                'comment', 'rating', 'warning' => 'content.moderate',
                default => 'support.moderate_reported_accounts',
            };
            abort_unless($actor->hasPermission($permission), 403);
            if ($violation->content_type === 'private_message') {
                abort_unless($actor->hasPermission('conversations.review_private'), 403);
            }
        } else {
            $this->assertModeration($actor, $target, $action->scope);
        }
        abort_if((int) $action->actor_user_id === (int) $actor->id
            || ($violation && (int) $violation->confirmed_by_user_id === (int) $actor->id), 403, 'يُراجع الاعتراض موظف مخوّل آخر.');
    }

    private function groupFor(SupportTask $task): SupportReportGroup
    {
        abort_unless($task->source_type === 'report', 404);

        return SupportReportGroup::query()->findOrFail($task->source_id);
    }

    private function assertReview(User $actor, SupportTask $task): void
    {
        abort_unless($actor->hasPermission('support.handle_reports'), 403);
        $this->tasks->assertTaskOwnership($actor, $task);
        $claimed = $task->claimed_at && (int) $task->assigned_to_user_id === (int) $actor->id;
        $executive = ($actor->is_platform_owner || $actor->hasRole('super_admin')) && ($task->status === 'escalated' || ($task->isClosed() && $task->escalated_at));
        if (!$claimed && !$executive) throw new ConflictHttpException('استلم مهمة البلاغات أولًا.');
    }

    private function canModerate(User $actor, string $scope): bool
    {
        return $actor->hasPermission(in_array($scope, ['listing', 'image', 'video'], true) ? 'listings.moderate' : 'support.moderate_reported_accounts');
    }

    private function protected(User $actor, User $target): bool
    {
        return $target->is($actor) || $target->is_platform_owner || $target->hasRole('super_admin')
            || $target->account_status === User::STATUS_DELETED;
    }

    private function assertModeration(User $actor, User $target, string $scope): void
    {
        abort_unless($this->canModerate($actor, $scope) && !$this->protected($actor, $target), 403);
    }

    private function liftAction(User $actor, User $target, SupportModerationAction $action, string $reason): void
    {
        if ($action->scope === 'image' && $action->property_image_id !== null) {
            $listing = Property::query()->where('user_id', $target->id)
                ->lockForUpdate()->findOrFail($action->property_id);
            abort_if($listing->images()->count() >= 12, 409, 'يتجاوز إرجاع الصورة الحد الأقصى لصور الإعلان.');
        }
        $action->forceFill(['lifted_at' => now(), 'lifted_by_user_id' => $actor->id, 'lift_reason' => $reason])->save();
        $this->notify($target, $action, SupportModerationAction::LIFT_NOTICE_TITLE);
    }

    private function notify(User $target, SupportModerationAction $action, string $title): void
    {
        PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
        $summary = $action->expires_at && !$action->lifted_at
            ? 'افتح تفاصيل القرار لمعرفة السبب والمدة.'
            : 'افتح تفاصيل القرار لمعرفة السبب.';
        $this->notifications->create(
            $target->id, 'support_moderation', $title, $summary,
            'support_moderation', $action->id, [
                'scope' => $action->scope, 'property_id' => $action->property_id,
                'expires_at' => $action->lifted_at ? null : $action->expires_at?->toIso8601String(),
            ],
        );
    }

    public function moderationHistory(int $taskId): array
    {
        $history = [];
        $events = SupportTaskEvent::query()->where('support_task_id', $taskId)
            ->where('event', 'report_group_decision')->orderBy('id')->get(['metadata']);
        foreach ($events as $event) {
            $data = $event->metadata;
            $actionId = (int) ($data['moderation_id'] ?? 0);
            if ($actionId <= 0) continue;
            if (($data['action'] ?? null) === 'lift') {
                $history[$actionId]['lift_reason'] = $data['reason'] ?? null;
            } elseif (isset($data['property_title'])) {
                $history[$actionId]['property_title'] = $data['property_title'];
            }
        }

        return $history;
    }

    private function recordDecision(User $actor, SupportTask $task, string $action, string $reason, string $clientKey, Request $request, ?int $moderationId, ?string $propertyTitle = null, ?SupportCase $case = null, ?string $severity = null): SupportTaskEvent
    {
        $metadata = ['action' => $action, 'reason' => $reason, 'moderation_id' => $moderationId, 'client_key' => $clientKey];
        if ($propertyTitle !== null) $metadata['property_title'] = $propertyTitle;
        if ($case !== null) $metadata['case_id'] = $case->id;
        if ($severity !== null) $metadata['severity'] = $severity;
        $event = SupportTaskEvent::query()->create([
            'support_task_id' => $task->id, 'actor_user_id' => $actor->id, 'actor_name_snapshot' => $actor->name,
            'event' => 'report_group_decision', 'from_status' => $task->status,
            'to_status' => match ($action) { 'resolve' => 'completed', 'dismiss' => 'rejected', default => $task->status },
            'metadata' => $metadata, 'created_at' => now(),
        ]);
        $this->audit->record($actor, 'support.report_group_decision', $task, $metadata, $request, $task->metadata['reported_user_id']);

        return $event;
    }
}
