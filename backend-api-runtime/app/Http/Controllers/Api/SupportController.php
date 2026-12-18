<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdvertiserRating;
use App\Models\AuditLog;
use App\Models\BrokerDealOutcome;
use App\Models\ListingComment;
use App\Models\MessageThread;
use App\Models\SupportModerationAction;
use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportCaseMessage;
use App\Models\SupportCaseEvent;
use App\Models\SupportTask;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BrokerDealService;
use App\Services\PlatformSettingsService;
use App\Services\SupportCaseService;
use App\Services\SupportCaseFiles;
use App\Services\SupportHelpService;
use App\Services\SupportReportEvidence;
use App\Services\SupportReportGroups;
use App\Services\TemporaryAccountSuspension;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;
use App\Services\SupportTaskService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use App\Models\PropertyPlatformReceivable;

class SupportController extends Controller
{
    public function __construct(
        private readonly SupportCaseService $support,
        private readonly AuditLogService $audit,
        private readonly PlatformSettingsService $settings,
        private readonly SupportTaskService $tasks,
        private readonly SupportCaseFiles $files,
        private readonly SupportHelpService $help,
        private readonly SupportReportGroups $reportGroups,
    ) {}

    public function mine(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $cases = SupportCase::query()->where('requester_user_id', $user->id)
            ->where(fn ($case) => $case->where('kind', '<>', 'report')->orWhereNotNull('report_contacted_at'));
        if ($request->query('view') === 'assistant') {
            $cases->where('kind', 'support_ticket')->whereNull('target_type')->whereNull('target_id')
                ->whereNotNull('intake_key')->whereIn('channel', ['assistant', 'human'])
                ->whereIn('status', SupportCaseService::ACTIVE_STATUSES);
        }
        $unread = DB::table('user_notifications')->where('user_id',$user->id)->where('entity_type','support_case')
            ->whereIn('type', ['support_reply', 'support_handoff_claimed'])->whereNull('read_at');
        $public = SupportCaseMessage::query()->whereColumn('support_case_id','support_cases.id')->where('is_internal',false)->latest('id')->limit(1);
        $page=(clone $cases)->select('support_cases.*')
            ->addSelect(['last_message_preview'=>(clone $public)->select('body'), 'visible_activity_at'=>(clone $public)->select('created_at'),
                'last_message_actor_role'=>(clone $public)->select('actor_role'),
                'unread_count'=>(clone $unread)->selectRaw('count(*)')->whereColumn('entity_id','support_cases.id')])
            ->withCasts(['visible_activity_at' => 'datetime'])
            ->orderByDesc('visible_activity_at')->latest('id')->paginate(max(1,min((int)$request->input('per_page',30),50)));
        return response()->json([
            'data'=>collect($page->items())->map(fn(SupportCase $case)=>$this->summary($case))->values(),
            'meta'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total(),'unread_count'=>$unread->whereIn('entity_id', $cases->select('id'))->count()],
        ]);
    }

    public function help(): JsonResponse
    {
        return response()->json(['data' => $this->help->questions()]);
    }

    public function openInteraction(Request $request): JsonResponse
    {
        $v = $request->validate([
            'channel' => ['required', Rule::in(['human', 'assistant'])],
            'body' => ['nullable', 'required_without:attachment', 'string', 'min:2', 'max:5000'],
            'client_key' => ['required', 'uuid'],
            'defer_assistant' => ['sometimes', 'boolean'],
            'attachment' => SupportCaseFiles::RULES,
        ]);
        $user = $request->user();
        $v['body'] ??= 'أحتاج مساعدة في المرفق.';
        $case = $this->files->withUpload($request->file('attachment'), function () use ($user, $v, $request): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = SupportCase::query()->where('requester_user_id', $user->id)
                ->where('intake_key', $v['client_key'])->first();
            if ($existing) {
                if ($existing->target_type !== null || $existing->description !== trim($v['body'])) {
                    throw new ConflictHttpException('مفتاح الرسالة مرتبط بإرسال سابق.');
                }
                return [$existing, null];
            }

            $case = $this->support->create($user, 'support_ticket', 'محادثة مع الدعم', trim($v['body']), null,
                null, 'other', 'normal', $request, channel: 'assistant', intakeKey: $v['client_key']);

            return [$case, $this->files->lastMessage($case)];
        });

        return $this->interactionResponse($case, $user, $request->boolean('defer_assistant'), 201);
    }

    public function assistantReply(Request $request, SupportCase $case): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $case->requester_user_id === (int) $user->id && $case->visibleToRequester(), 404);
        $input = $request->validate(['message_id' => ['required', 'integer', 'min:1']]);
        $updated = $this->answerPendingInteraction($case, $user, (int) $input['message_id']);

        return response()->json(['data' => $this->detail($updated, false)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function interactionResponse(SupportCase $case, User $user, bool $deferAssistant, int $status = 200): JsonResponse
    {
        if (!$deferAssistant) {
            $case = $this->answerPendingInteraction($case, $user);
        }

        return response()->json(['data' => $this->detail($case, false)], $status)
            ->header('Cache-Control', 'private, no-store');
    }

    private function answerPendingInteraction(SupportCase $case, User $user, ?int $expectedMessageId = null): SupportCase
    {
        if ($case->channel !== 'assistant' || in_array($case->status, SupportCaseService::CLOSED_STATUSES, true)) {
            return $case;
        }

        $answered = Cache::lock('support:assistant:case:'.$case->id, 60)->get(function () use ($case, $user, $expectedMessageId): SupportCase {
            $current = $case->fresh();
            return $this->help->respond($current, $user, $expectedMessageId);
        });

        // Another request can be generating this reply. A GET can still read the persisted conversation.
        return $answered ?: $case->fresh();
    }

    public function handoff(Request $request, SupportCase $case): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $case->requester_user_id === (int) $user->id && $case->visibleToRequester(), 404);
        $input = $request->validate([
            'offer_message_id' => ['required', 'integer', 'min:1'],
            'accepted' => ['required', 'boolean'],
        ]);
        $updated = $this->help->handoff($case, $user, (int) $input['offer_message_id'], (bool) $input['accepted']);

        return response()->json(['data' => $this->detail($updated, false)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function fileMine(Request $request, SupportCase $case, int $file): Response
    {
        abort_unless((int) $case->requester_user_id === (int) $request->user()->id && $case->visibleToRequester(), 404);

        return $this->files->response($case, $file, false);
    }

    public function fileAdmin(Request $request, SupportCase $case, int $file): Response
    {
        if ($case->kind === 'report' && (!$case->report_contacted_at || $this->files->isOriginalReportAttachment($case, $file))) {
            $this->reportGroups->assertEvidenceAccess($request->user(), $case);
        } else {
            $this->tasks->assertCaseAccess($request->user(), $case);
        }

        return $this->files->response($case, $file, true);
    }

    public function restorePublication(Request $request, SupportCase $case): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:2000']]);
        abort_unless($case->target_type === 'publication_hold' && $case->reason_code === 'decision_review', 404);
        DB::transaction(function () use ($actor, $case, $input, $request): void {
            $owner = User::query()->lockForUpdate()->findOrFail($case->requester_user_id);
            $appeal = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
            $this->tasks->assertCaseAccess($actor, $appeal);
            abort_unless((int) $owner->support_publication_hold_case_id === (int) $appeal->target_id, 409, 'رُفع إيقاف النشر.');
            $owner->forceFill(['support_publication_hold_case_id' => null])->save();
            \App\Services\PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
            app(\App\Services\UserNotificationService::class)->create($owner->id, 'support_publication_restored',
                'أُعيد تفعيل النشر', trim($input['reason']), 'support_report_decision', $appeal->target_id);
            $this->audit->record($actor, 'support.publication_restored', $appeal, ['reason' => trim($input['reason'])], $request, $owner->id);
        });

        return response()->json(['message' => 'تم رفع إيقاف النشر.']);
    }

    public function suggestReply(Request $request, SupportCase $case): JsonResponse
    {
        $this->tasks->assertCaseAccess($request->user(), $case);
        $messages = $case->messages()->reorder()->where('actor_role', 'requester')->latest('id')->limit(3)->pluck('body');
        $requester = User::query()->find($case->requester_user_id);
        $suggestion = $requester && $messages->isNotEmpty() && $case->kind !== 'report' && $case->target_type !== 'moderation_appeal'
            ? $this->help->tryAnswer($requester, $messages->first()) : null;

        return response()->json(['data' => [
            'summary' => $messages->reverse()->map(fn ($message) => mb_substr($message, 0, 260))->implode("\n"),
            'reply' => $suggestion['body'] ?? '',
        ]]);
    }

    public function retiredTicket(): JsonResponse
    {
        return response()->json([
            'code' => 'support_chat_required',
            'message' => 'ابدأ محادثة من صفحة الدعم في النسخة المحدّثة من التطبيق.',
        ], 410);
    }

    public function report(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $validated=$request->validate([
            'target_type'=>['required',Rule::in(['listing','listing_image','listing_video','comment','rating','advertiser'])],
            'target_id'=>['required','integer','min:1'],
            'video_id'=>['required_if:target_type,listing_video', 'prohibited_unless:target_type,listing_video', 'uuid'],
            'property_id'=>['nullable','integer','min:1','required_if:target_type,listing_image',
                Rule::prohibitedIf(fn () => !in_array($request->input('target_type'), ['advertiser','listing_image'], true))],
            'conversation_id'=>['nullable','integer','min:1','prohibited_unless:target_type,advertiser'],
            'reason'=>['required',Rule::in(['spam','fraud','abuse','misleading','duplicate','privacy','harassment',
                'impersonation','dangerous_content','child_safety','extortion','threat','intellectual_property','other'])],
            'details'=>['required','string','min:5','max:5000'],
            'attachment' => SupportCaseFiles::RULES,
        ]);
        $targetType = $validated['target_type'];
        $targetId = (int) $validated['target_id'];
        $videoId = $validated['video_id'] ?? null;
        $propertyId = isset($validated['property_id']) ? (int) $validated['property_id'] : null;
        $conversationId = $validated['conversation_id'] ?? null;
        if ($conversationId !== null) {
            MessageThread::query()->whereHas('participants', fn ($participant) => $participant->where('user_id', $user->id))
                ->whereHas('participants', fn ($participant) => $participant->where('user_id', $targetId))
                ->findOrFail($conversationId);
            $targetOwner = $targetId;
        } else {
            [, $targetOwner] = $this->validateReportTarget($targetType, $targetId, $propertyId, $user, $videoId);
        }
        abort_if($targetOwner === null, 404);
        if ((int) $targetOwner === (int) $user->id) throw ValidationException::withMessages(['target_id' => ['ما تقدر تبلغ عن حسابك أو محتواك.']]);
        $case = $this->files->withUpload($request->file('attachment'), function () use (
            $user, $validated, $request, $propertyId, $targetOwner, $targetType, $targetId, $conversationId, $videoId,
        ): array {
            $target = User::query()->lockForUpdate()->findOrFail($targetOwner);
            [$content, $currentOwner] = $conversationId !== null
                ? [$target, (int) $target->id] : $this->validateReportTarget($targetType, $targetId, $propertyId, $user, $videoId);
            abort_unless($currentOwner === (int) $target->id, 404);
            $contextPropertyId = match ($targetType) {
                'listing', 'listing_video' => $targetId,
                'comment' => $content->property_id,
                'rating' => $content->source_property_id,
                default => $propertyId,
            };
            $listing = match ($targetType) {
                'listing' => $content,
                'comment', 'rating', 'listing_image', 'listing_video' => $contextPropertyId !== null
                    ? Property::query()->publiclyAvailable()->find($contextPropertyId, ['id', 'title']) : null,
                default => $propertyId !== null ? Property::query()->publiclyAvailable()
                    ->where('user_id', $target->id)->findOrFail($propertyId, ['id', 'title']) : null,
            };
            $duplicate=SupportCase::query()->where('kind','report')->where('requester_user_id',$user->id)
                ->where('target_type',$targetType)->where('target_id',$targetId)
                ->when($videoId, fn ($query) => $query->where('listing_video_id', $videoId))
                ->whereIn('report_group_id', DB::table('support_report_groups')->where('reported_user_id', $target->id)->whereNull('closed_at')->select('id'))
                ->latest('id')->first();
            if ($duplicate) throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'code' => 'report_already_received', 'message' => 'وصل بلاغك سابقًا.', 'reference' => $duplicate->reference,
            ],409)->header('Cache-Control', 'private, no-store'));
            $priority=in_array($validated['reason'],['fraud','abuse','privacy'],true)?'high':'normal';
            $subject = match ($targetType) {
                'advertiser' => 'بلاغ عن معلن',
                'comment' => 'بلاغ عن تعليق',
                'rating' => 'بلاغ عن تقييم',
                'listing_image' => 'بلاغ عن صورة إعلان',
                'listing_video' => 'بلاغ عن فيديو إعلان',
                default => 'بلاغ عن إعلان',
            };
            $case = $this->support->create($user, 'report', $subject, trim($validated['details']),
                $targetType, $targetId, $validated['reason'], $priority, $request,
                contextPropertyId: $contextPropertyId);
            $snapshot = SupportReportEvidence::publicContent(
                $case, $listing, $content instanceof ListingComment || $content instanceof AdvertiserRating ? $content : null,
                $content instanceof \App\Models\PropertyImage ? $content : null,
            );
            if ($content instanceof \App\Models\ListingVideo) {
                $case->forceFill(['listing_video_id'=>$content->id])->save();
                $snapshot['video'] = ['id'=>$content->id, 'attempt'=>$content->attempt,
                    'duration_ms'=>$content->duration_ms, 'renditions'=>$content->renditions];
            }
            SupportReportEvidence::store($case, $snapshot);
            $this->reportGroups->register($case, $target);

            return [$case, $this->files->lastMessage($case)];
        });
        return response()->json(['message' => 'تم إرسال البلاغ.', 'reference' => $case->reference], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function reportStatus(Request $request, string $reference): JsonResponse
    {
        $case = SupportCase::query()->where('requester_user_id', $request->user()->id)
            ->where('reference', $reference)->where(fn ($query) => $query->where('kind', 'report')
                ->orWhere('target_type', 'ai_answer'))->firstOrFail();
        $task = $case->report_group_id !== null
            ? SupportTask::query()->where('source_type', 'report')->where('source_id', $case->report_group_id)->first()
            : null;
        $status = match (true) {
            $task?->isClosed() === true, in_array($case->status, SupportCaseService::CLOSED_STATUSES, true) => 'reviewed',
            $task?->claimed_at !== null, $case->status !== 'open' => 'in_review',
            default => 'received',
        };

        return response()->json(['data' => [
            'reference' => $case->reference,
            'status' => $status,
            'received_at' => $case->created_at->toIso8601String(),
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function moderationNotice(Request $request, SupportModerationAction $action): JsonResponse
    {
        abort_unless((int) $action->user_id === (int) $request->user()->id, 404);
        $suspension = TemporaryAccountSuspension::forRequest($request);
        abort_if($suspension !== null && $suspension->restriction_kind !== SupportModerationAction::AUTOMATIC_KIND
            && !$suspension->is($action), 404);
        $lifted = $action->lifted_at !== null;
        $notice = \App\Models\UserNotification::query()->where('user_id', $action->user_id)
            ->where('entity_type', 'support_moderation')->where('entity_id', $action->id)
            ->where('title', $lifted ? '=' : '<>', SupportModerationAction::LIFT_NOTICE_TITLE)
            ->latest('id')->firstOrFail();
        $expiresAt = $action->expires_at;
        $expired = !$lifted && $expiresAt !== null && !$expiresAt->isFuture();
        $history = $action->task_id ? ($this->reportGroups->moderationHistory($action->task_id)[$action->id] ?? []) : [];
        $reason = $lifted ? ($action->lift_reason ?? $history['lift_reason'] ?? $notice->body ?? $action->reason) : $action->reason;
        $propertyTitle = $history['property_title'] ?? null;
        if ($propertyTitle === null && $action->property_id !== null) {
            $propertyTitle = Property::query()->whereKey($action->property_id)->value('title');
        }
        $appeal = $this->reportGroups->appealFor($action);
        $outcome = $appeal?->events()->where('event', 'moderation_appeal_decided')->first()?->metadata;

        return response()->json(['data' => [
            'title' => $notice->title, 'reason' => $reason,
            'scope' => $action->scope, 'property_id' => $action->property_id, 'property_title' => $propertyTitle,
            'lifted' => $lifted, 'expired' => $expired,
            'active_account_suspension' => $suspension?->is($action) === true,
            'automatic' => $action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND,
            'started_at' => $action->created_at?->toIso8601String(),
            'ends_at' => $expiresAt?->toIso8601String(),
            'until' => !$lifted && !$expired ? $expiresAt?->copy()->setTimezone('Asia/Aden')->format('Y-m-d H:i') : null,
            'can_request_review' => $appeal === null && $this->reportGroups->appealOpen($action),
            'appeal' => $appeal === null ? null : [
                'reference' => $appeal->reference, 'status' => $appeal->status,
                'decision' => $outcome['decision'] ?? null, 'reason' => $outcome['reason'] ?? null,
            ],
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function appealModeration(Request $request, SupportModerationAction $action): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $action->user_id === (int) $user->id, 404);
        $suspension = TemporaryAccountSuspension::forRequest($request);
        abort_if($suspension !== null && $suspension->restriction_kind !== SupportModerationAction::AUTOMATIC_KIND
            && !$suspension->is($action), 404);
        $input = $request->validate(['body' => ['required', 'string', 'min:5', 'max:5000']]);
        $appeal = $this->reportGroups->requestAppeal($user, $action, trim($input['body']), $request);

        return response()->json(['data' => ['reference' => $appeal->reference, 'status' => $appeal->status]])
            ->header('Cache-Control', 'private, no-store');
    }

    public function decideModerationAppeal(Request $request, SupportCase $case): JsonResponse
    {
        $input = $request->validate([
            'decision' => ['required', Rule::in(['uphold', 'lift'])],
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'client_key' => ['required', 'uuid'],
        ]);
        $input['reason'] = trim($input['reason']);
        $this->reportGroups->decideAppeal($request->user(), $case, $input, $request);

        return response()->json(['data' => ['saved' => true]])->header('Cache-Control', 'private, no-store');
    }

    public function listingDecision(Request $request, Property $property): JsonResponse
    {
        abort_unless((int) $property->user_id === (int) $request->user()->id, 404);
        $canReview = in_array($property->review_status, ['returned_for_correction', 'rejected_duplicate'], true);
        $review = $canReview
            ? $property->reviews()->where('action', $property->review_status)->reorder('id', 'desc')->first() : null;
        $previous = $review ? (int) ($review->metadata['previous_property_id'] ?? 0) : 0;

        return response()->json(['data' => [
            'title' => $property->title,
            'status' => $property->review_status,
            'reason' => $property->last_review_reason,
            'previous_property_id' => $previous && Property::query()->publiclyAvailable()->whereKey($previous)->exists() ? $previous : null,
            'can_request_review' => $canReview,
            'support_case_id' => $canReview ? $this->listingConversations($property)->latest('id')->value('id') : null,
        ]]);
    }

    public function reviewListingDecision(Request $request, Property $property): JsonResponse
    {
        $user = $request->user();
        abort_unless((int) $property->user_id === (int) $user->id, 404);
        if (!$request->hasAny(['body', 'client_key'])) {
            $existing = $this->listingConversations($property)->latest('id')->first();
            if ($existing) return response()->json(['data' => $this->detail($existing, false)]);
        }
        $data = $request->validate([
            'body' => ['nullable', 'required_without:attachment', 'string', 'min:2', 'max:5000'],
            'client_key' => ['required', 'uuid'],
            'attachment' => SupportCaseFiles::RULES,
        ], [
            'body.required' => 'أرسل رسالتك من صفحة قرار الإعلان في النسخة المحدّثة لبدء المحادثة.',
        ]);
        $case = $this->files->withUpload($request->file('attachment'), function () use ($request, $user, $property, $data): array {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $listing = Property::query()->where('user_id', $user->id)->lockForUpdate()->findOrFail($property->id);
            $body = trim($data['body']);
            $key = $data['client_key'];
            $prior = SupportCase::query()->where('requester_user_id', $user->id)->where('intake_key', $key)->first();
            if ($prior) {
                if ($prior->target_type !== 'listing' || (int) $prior->target_id !== $listing->id || $prior->description !== $body) {
                    throw new ConflictHttpException('مفتاح الرسالة مرتبط بإرسال سابق.');
                }
                return [$prior, null];
            }
            abort_unless(in_array($listing->review_status, ['returned_for_correction', 'rejected_duplicate'], true), 409);
            $case = $this->listingConversations($listing)->latest('id')->lockForUpdate()->first();
            if ($case) {
                if ($this->support->sentMessage($case, $user, $key, $body)) return [$case, null];
                $case = $this->support->requesterReply($user, $case, $body, $request, $key);
            } else {
                $review = $listing->review_status === 'returned_for_correction' ? $this->tasks->projectListing($listing) : null;
                $case = $this->support->create($user, 'support_ticket', 'مراجعة قرار إعلان', $body, 'listing',
                    $listing->id, $review ? 'listing_correction' : 'decision_review', 'normal', $request,
                    channel: 'human', intakeKey: $key, reviewTaskId: $review?->id);
            }

            return [$case, $this->files->lastMessage($case)];
        });

        return response()->json(['data' => $this->detail($case, false)]);
    }

    private function listingConversations(Property $listing): \Illuminate\Database\Eloquent\Builder
    {
        return SupportCase::query()->where('requester_user_id', $listing->user_id)
            ->where('target_type', 'listing')->where('target_id', $listing->id)
            ->whereIn('reason_code', ['decision_review', 'listing_correction'])
            ->whereIn('status', SupportCaseService::ACTIVE_STATUSES);
    }

    public function reviewPublicationHold(Request $request, SupportCase $case): JsonResponse
    {
        abort_unless((int) $request->user()->support_publication_hold_case_id === (int) $case->id, 404);

        return $this->openAppeal($request, 'publication_hold', $case->id, 'مراجعة إيقاف النشر', 'أطلب مراجعة قرار إيقاف النشر.');
    }

    public function publicationHold(Request $request, SupportCase $case): JsonResponse
    {
        $decision = \App\Models\UserNotification::query()->where('user_id', $request->user()->id)
            ->where('entity_type', 'support_report_decision')->where('entity_id', $case->id)
            ->whereIn('type', ['support_publication_hold', 'support_publication_restored'])
            ->latest('id')->firstOrFail();

        return response()->json(['data' => [
            'title' => $decision->title,
            'reason' => $decision->body,
            'can_request_review' => (int) $request->user()->support_publication_hold_case_id === (int) $case->id,
        ]]);
    }

    private function openAppeal(Request $request, string $targetType, int $targetId, string $title, string $description): JsonResponse
    {
        $user = $request->user();
        $case = DB::transaction(function () use ($request, $user, $targetType, $targetId, $title, $description): SupportCase {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $existing = SupportCase::query()->where('requester_user_id', $user->id)
                ->where('target_type', $targetType)->where('target_id', $targetId)
                ->whereNull('review_task_id')->where('reason_code', 'decision_review')
                ->whereIn('status', SupportCaseService::ACTIVE_STATUSES)->first();

            return $existing ?? $this->support->create($user, 'support_ticket', $title, $description, $targetType,
                $targetId, 'decision_review', 'normal', $request, channel: 'human');
        });

        return response()->json(['data' => $this->detail($case, false)]);
    }

    public function showMine(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int)$case->requester_user_id===(int)$user->id && $case->visibleToRequester(),404);
        return DB::transaction(function () use ($case, $user, $request): JsonResponse {
            $current = SupportCase::query()->where('requester_user_id',$user->id)->lockForUpdate()->findOrFail($case->id);
            if ($current->target_type === \App\Services\ReceivableFollowUpService::SOURCE_TYPE
                && !SupportCaseEvent::query()->where('support_case_id', $current->id)->where('event', 'requester_opened')->exists()) {
                SupportCaseEvent::query()->create([
                    'support_case_id' => $current->id, 'actor_user_id' => $user->id, 'actor_name_snapshot' => $user->name,
                    'event' => 'requester_opened', 'from_status' => $current->status, 'to_status' => $current->status,
                    'metadata' => ['receivable_id' => $current->target_id], 'created_at' => now(),
                ]);
                $this->audit->record($user, 'finance.receivable_conversation_opened', $current,
                    ['receivable_id' => $current->target_id, 'task_id' => $current->review_task_id], $request, $user->id);
            }
            DB::table('user_notifications')->where('user_id',$user->id)->whereIn('type', ['support_reply', 'support_handoff_claimed'])
                ->where('entity_type','support_case')->where('entity_id',$case->id)->whereNull('read_at')->update(['read_at'=>now()]);
            return response()->json(['data'=>$this->detail($current,false)]);
        });
    }

    public function replyMine(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless((int) $case->requester_user_id === (int) $user->id && $case->visibleToRequester(), 404);
        $v = $request->validate([
            'body' => ['nullable', 'required_without:attachment', 'string', 'min:2', 'max:5000'],
            'client_key' => ['nullable', 'string', 'max:90'],
            'attachment' => SupportCaseFiles::RULES,
            'defer_assistant' => ['sometimes', 'boolean'],
        ]);
        $v['body'] ??= 'أحتاج مساعدة في المرفق.';
        $case = $this->files->withUpload($request->file('attachment'), function () use ($user, $case, $v, $request): array {
            $case = SupportCase::query()->where('requester_user_id',$user->id)->lockForUpdate()->findOrFail($case->id);
            $key = $v['client_key'] ?? null;
            if ($this->support->sentMessage($case,$user,$key,trim($v['body']))) return [$case,null];
            $updated = $this->support->requesterReply($user, $case, trim($v['body']), $request, $key);

            return [$updated, $this->files->lastMessage($updated)];
        });

        return $this->interactionResponse($case, $user, $request->boolean('defer_assistant'));
    }

    public function queue(Request $request): JsonResponse
    {
        $this->support->escalateOverdue($request);
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate([
            'kind'=>['nullable',Rule::in(['report','support_ticket'])],
            'status'=>['nullable',Rule::in(['open','in_progress','waiting_requester','resolved','dismissed'])],
            'priority'=>['nullable',Rule::in(['normal','high','urgent'])],
            'escalated'=>['nullable','boolean'],
            'assigned_to_me'=>['nullable','boolean'],
            'assigned_to_user_id'=>['nullable','integer','exists:users,id'],
        ]);
        $query=$this->scopedCases($actor)->latest('id');
        foreach(['kind','status','priority'] as $field) if(!empty($validated[$field])) $query->where($field,$validated[$field]);
        if(array_key_exists('escalated',$validated)) $validated['escalated']?$query->whereNotNull('escalated_at'):$query->whereNull('escalated_at');
        if(!empty($validated['assigned_to_me'])) $query->where('assigned_to_user_id',$actor->id);
        if(!empty($validated['assigned_to_user_id'])){
            if((int)$validated['assigned_to_user_id']!==(int)$actor->id && !$actor->hasPermission('support.reassign')) abort(403);
            $query->where('assigned_to_user_id',(int)$validated['assigned_to_user_id']);
        }
        $page=$query->paginate(max(1,min((int)$request->input('per_page',40),100)));
        return response()->json([
            'data'=>collect($page->items())->map(fn(SupportCase $case)=>$this->queueSummary($case))->values(),
            'meta'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()],
        ]);
    }

    public function showAdmin(Request $request, SupportCase $case): Response
    {
        /** @var User $actor */ $actor=$request->user();
        $task = $this->tasks->assertCaseAccess($actor, $case);
        $this->assertLinkedCaseAccess($actor, $case);

        $appealReport = app(SupportReportGroups::class)->videoAppealReport($actor, $task, $case);
        $appealVideo = $appealReport
            ? app(ListingVideoController::class)->evidencePresentation($task, $appealReport) : null;
        $privateAppealReport = app(SupportReportGroups::class)->privateAppealReport($actor, $task, $case);
        $revision = null;
        if ($case->kind === 'support_ticket') {
            $revision = hash('sha256', json_encode([
                $actor->id,
                $case->getAttributes(),
                $case->messages()->reorder()->max('id'),
                $case->events()->reorder()->max('id'),
                $appealVideo,
                $privateAppealReport?->id,
            ], JSON_THROW_ON_ERROR));
            $conditional = response('', 200, ['Cache-Control' => 'private, no-store'])->setEtag($revision);
            if ($conditional->isNotModified($request)) {
                return $conditional;
            }
        }

        DB::table('user_notifications')->where('user_id',$actor->id)->where('entity_type','support_task')
            ->where('entity_id',$task->id)->where('data->case_id',$case->id)->where('type','support_requester_reply')->whereNull('read_at')->update(['read_at'=>now()]);
        $this->audit->record($actor,'support.private_case_opened',$case,['reference'=>$case->reference,'kind'=>$case->kind],$request,$case->requester_user_id);
        $data = $this->detail($case, true);
        if ($appealVideo) $data['target_preview'] = ['video'=>$appealVideo];
        if ($privateAppealReport) {
            $data['target_preview'] = ['private_message' => [
                'conversation_report_id' => $privateAppealReport->id, 'appeal_case_id' => $case->id,
            ]];
        }
        $response = response()->json(['data' => $data])
            ->header('Cache-Control', 'private, no-store');

        return $revision === null ? $response : $response->setEtag($revision);
    }

    public function start(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->assertLinkedCaseAccess($actor, $case);
        $this->tasks->assertCaseAccess($actor, $case);
        $case=$this->support->start($actor,$case,$request);
        return response()->json(['message'=>'Support case started.','data'=>$this->detail($case,true)]);
    }

    public function replyAdmin(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->assertLinkedCaseAccess($actor, $case);
        $validated=$request->validate(['body'=>['required','string','min:2','max:5000']]);
        $key = $request->validate(['client_key'=>['nullable','string','max:90']])['client_key'] ?? null;
        $this->tasks->assertCaseAccess($actor, $case);
        $case=$this->support->staffReply($actor,$case,trim($validated['body']),$request,$key);
        return response()->json(['message'=>'Support reply sent.','data'=>$this->detail($case,true)]);
    }

    public function note(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->assertLinkedCaseAccess($actor, $case);
        $this->tasks->assertCaseAccess($actor, $case);
        $validated=$request->validate(['body'=>['required','string','min:2','max:5000']]);
        $case=$this->support->internalNote($actor,$case,trim($validated['body']),$request);
        return response()->json(['message'=>'Internal note added.','data'=>$this->detail($case,true)]);
    }

    public function updateStatus(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->assertLinkedCaseAccess($actor, $case);
        $this->tasks->assertCaseAccess($actor, $case);
        $validated=$request->validate(['status'=>['required',Rule::in(['open','in_progress','waiting_requester','resolved','dismissed'])]]);
        abort_if($case->target_type === 'moderation_appeal' && in_array($validated['status'], SupportCaseService::CLOSED_STATUSES, true),
            409, 'استخدم قرار الاعتراض لإغلاق الحالة.');
        $case=$this->support->setStatus($actor,$case,$validated['status'],$request);
        return response()->json(['message'=>'Support status updated.','data'=>$this->detail($case,true)]);
    }

    public function assign(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['user_id'=>['required','integer','exists:users,id']]);
        $assignee=User::query()->findOrFail((int)$validated['user_id']);
        $task = $this->tasks->caseTaskInTeam($actor, $case);
        $this->tasks->assign($actor, $task, $assignee, $request);
        $case = $case->fresh();
        return response()->json(['message'=>'Support case assigned.','data'=>$this->detail($case,true)]);
    }

    public function reopen(Request $request, SupportCase $case): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['reason'=>['required','string','min:3','max:1000']]);
        $this->tasks->caseTaskInTeam($actor, $case);
        $case=$this->support->reopen($actor,$case,trim($validated['reason']),$request);
        return response()->json(['message'=>'Support case reopened.','data'=>$this->detail($case,true)]);
    }

    public function escalate(Request $request, SupportCase $case): JsonResponse
    {
        $validated=$request->validate(['reason'=>['required','string','min:3','max:1000']]);
        $this->tasks->caseTaskInTeam($request->user(), $case);
        $updated=$this->support->escalate($request->user(),$case,(string)$validated['reason'],$request);
        return response()->json(['message'=>'Support case escalated.','data'=>$this->detail($updated,true)]);
    }

    public function agents(Request $request): JsonResponse
    {
        $actor = $request->user();
        $people = User::query()->with('roles')->where('email','<>','stage5-owner@local.invalid')->orderBy('name');
        if (!$actor->is_platform_owner && !$actor->hasRole('super_admin')) {
            $people->whereIn('id', array_column($this->tasks->teamMetrics($actor), 'id'));
        }
        $cases = $this->scopedCases($actor);
        $users=$people->get()
            ->filter(fn(User $user)=>$user->is_platform_owner || $user->hasPermission('support.handle_reports') || $user->hasPermission('support.manage'));
        return response()->json(['data'=>$users->map(fn(User $user)=>[
            'id'=>$user->id,'name'=>$user->name,'phone'=>$user->phone,'account_status'=>$user->account_status,'roles'=>$user->roleKeys(),
            'active_cases'=>(clone $cases)->where('assigned_to_user_id',$user->id)->whereIn('status',SupportCaseService::ACTIVE_STATUSES)->count(),
        ])->values()]);
    }

    public function userContext(Request $request, User $user): JsonResponse
    {
        abort_if($user->account_status === User::STATUS_DELETED, 404);
        $cases=$this->scopedCases($request->user())->where('requester_user_id',$user->id)->latest('id')->limit(30)->get();
        return response()->json(['data'=>[
            'user'=>[
                'id'=>$user->id,'name'=>$user->name,'email'=>$user->email,'phone'=>$user->phone,
                'account_status'=>$user->account_status,'account_type'=>$user->account_type,
                'broker_verification_status'=>$user->broker_verification_status,
                'has_outstanding_dues'=>PropertyPlatformReceivable::query()->where('advertiser_user_id', $user->id)->outstanding()->exists(),
                'financial_hold_active'=>false,
                'can_restore_financial_hold'=>false,
            ],
            'support_cases'=>$cases->map(fn(SupportCase $case)=>$this->summary($case))->values(),
            'counts'=>['tickets'=>$cases->where('kind','support_ticket')->count(),'open'=>$cases->whereIn('status',SupportCaseService::ACTIVE_STATUSES)->count()],
        ]]);
    }

    public function restoreFinancialHold(): JsonResponse
    {
        return response()->json(['data' => ['restored_receivable_ids' => []]]);
    }

    public function worklog(Request $request): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['user_id'=>['nullable','integer','exists:users,id'],'days'=>['nullable','integer','min:1','max:90']]);
        $userId=(int)($validated['user_id']??$actor->id);
        if($userId!==$actor->id && !$actor->hasPermission('support.view_team_metrics')) abort(403);
        $days=(int)($validated['days']??14);
        $rows=AuditLog::query()->withoutErasedStaff()->where('actor_user_id',$userId)->where('created_at','>=',now()->subDays($days))
            ->where(function($q){$q->where('action','like','support.%')->orWhere('action','like','conversation.%')->orWhere('action','like','community.%')->orWhere('action','like','listing.%');})
            ->latest('id')->limit(250)->get();
        return response()->json(['data'=>$rows->map(fn(AuditLog $log)=>[
            'id'=>$log->id,'action'=>$log->action,'actor_name'=>$log->actor_name_snapshot,'subject_type'=>$log->subject_type,'subject_id'=>$log->subject_id,'target_user_id'=>$log->target_user_id,'metadata'=>$log->metadata,'created_at'=>$log->created_at?->toIso8601String(),
        ])->values()]);
    }

    public function escalateOverdue(Request $request): JsonResponse
    {
        $count=$this->support->escalateOverdue($request);
        return response()->json(['message'=>'Overdue SLA scan completed.','data'=>['escalated_count'=>$count]]);
    }

    public function summaryAdmin(Request $request): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $this->support->escalateOverdue($request);
        $warningHours=(int)$this->settings->get('support.sla_warning_hours',6);
        $active=SupportCaseService::ACTIVE_STATUSES;
        $cases = $this->scopedCases($actor);
        $data=[
            'new_tickets'=>(clone $cases)->where('kind','support_ticket')->where('status','open')->count(),
            'assigned_to_me'=>(clone $cases)->where('assigned_to_user_id',$actor->id)->whereIn('status',$active)->count(),
            'open'=>(clone $cases)->where('status','open')->count(),
            'in_progress'=>(clone $cases)->where('status','in_progress')->count(),
            'waiting_requester'=>(clone $cases)->where('status','waiting_requester')->count(),
            'escalated'=>(clone $cases)->whereNotNull('escalated_at')->whereIn('status',$active)->count(),
            'overdue_unescalated'=>(clone $cases)->whereIn('status',['open','in_progress'])->whereNull('escalated_at')->where('sla_due_at','<=',now())->count(),
            'new_reports'=>$this->tasks->queryFor($actor, ['type' => 'report', 'scope' => 'inbox'])->count(),
            'sla_warning'=>(clone $cases)->whereIn('status',['open','in_progress'])->whereNull('escalated_at')->whereBetween('sla_due_at',[now(),now()->addHours($warningHours)])->count(),
        ];
        if($actor->hasPermission('support.view_team_metrics')){
            $agents=User::query()->with('roles')->whereIn('id', array_column($this->tasks->teamMetrics($actor), 'id'))
                ->orderBy('name')->get()
                ->filter(fn(User $u)=>$u->hasRole('support_agent'));
            $data['team']=$agents->map(fn(User $u)=>[
                'id'=>$u->id,'name'=>$u->name,'roles'=>$u->roleKeys(),
                'assigned_active'=>(clone $cases)->where('assigned_to_user_id',$u->id)->whereIn('status',$active)->count(),
                'actions_7d'=>AuditLog::query()->where('actor_user_id',$u->id)->where('created_at','>=',now()->subDays(7))->where('action','like','support.%')->count(),
            ])->values();
        }
        return response()->json(['data'=>$data]);
    }

    private function scopedCases(User $actor): \Illuminate\Database\Eloquent\Builder
    {
        return SupportCase::query()->whereIn('id', $this->tasks->scopedCaseTasks($actor)->select('source_id'));
    }

    private function validateReportTarget(string $type, int $id, ?int $propertyId, User $viewer, ?string $videoId = null): array
    {
        return match($type){
            'listing'=>$this->listingTarget($id),
            'listing_image'=>$this->listingImageTarget($propertyId, $id),
            'listing_video'=>$this->listingVideoTarget($id, $videoId),
            'comment'=>$this->commentTarget($id),
            'rating'=>$this->ratingTarget($id, $viewer),
            'advertiser'=>$this->advertiserTarget($id),
        };
    }

    private function listingVideoTarget(int $propertyId, ?string $id): array
    {
        $property = Property::query()->publiclyAvailable()->findOrFail($propertyId);
        $video = \App\Models\ListingVideo::query()->where('property_id', $property->id)->findOrFail($id);
        abort_unless($video->publiclyPlayable($property), 404);

        return [$video, (int) $property->user_id];
    }

    private function listingTarget(int $id): array
    {
        $item = Property::query()->publiclyAvailable()->findOrFail($id);
        return [$item, (int) $item->user_id];
    }

    private function listingImageTarget(int $propertyId, int $imageId): array
    {
        $listing = Property::query()->publiclyAvailable()->findOrFail($propertyId);

        return [$listing->images()->findOrFail($imageId), (int) $listing->user_id];
    }
    private function commentTarget(int $id): array
    {
        $item = ListingComment::query()->publiclyVisible()
            ->whereHas('property', fn ($property) => $property->publiclyAvailable())->findOrFail($id);
        return [$item, $item->author_user_id ? (int) $item->author_user_id : null];
    }
    private function ratingTarget(int $id, User $viewer): array
    {
        $item = AdvertiserRating::query()->publiclyVisible()->where('advertiser_user_id', $viewer->id)
            ->confirmedCustomerRatings()->findOrFail($id);
        return [$item, (int) $item->rater_user_id];
    }
    private function advertiserTarget(int $id): array
    {
        $item = User::query()->findOrFail($id);
        abort_unless(Property::query()->where('user_id', $id)->publiclyAvailable()->exists()
            || app(\App\Services\BrokerRankingService::class)->query(null, false, true)->where('users.id', $id)->exists(), 404);
        return [$item, (int) $item->id];
    }

    private function queueSummary(SupportCase $case): array
    {
        $data=$this->summary($case);
        if($case->kind==='support_ticket') $data['subject']='محادثة دعم';
        return $data;
    }

    private function summary(SupportCase $case): array
    {
        return [
            'id'=>$case->id,'reference'=>$case->reference,'kind'=>$case->report_contacted_at ? 'support_ticket' : $case->kind,'channel'=>$case->channel,'subject'=>$case->report_contacted_at ? 'تواصل من مركز الدعم' : $case->subject,
            'last_message_preview'=>mb_substr((string)$case->last_message_preview,0,150),'last_message_actor_role'=>$case->last_message_actor_role,'unread_count'=>(int)$case->unread_count,
            'target_type'=>$case->report_contacted_at ? null : $case->target_type,'target_id'=>$case->report_contacted_at ? null : $case->target_id,'reason_code'=>$case->reason_code,
            'status'=>$case->status,'priority'=>$case->priority,'assigned_to_user_id'=>$case->assigned_to_user_id,
            'assigned_to_name'=>$case->assigned_to_name_snapshot,'sla_due_at'=>$case->sla_due_at?->toIso8601String(),
            'first_response_at'=>$case->first_response_at?->toIso8601String(),'resolved_at'=>$case->resolved_at?->toIso8601String(),
            'escalated_at'=>$case->escalated_at?->toIso8601String(),'escalation_level'=>(int)$case->escalation_level,
            'created_at'=>$case->created_at?->toIso8601String(),
            'last_activity_at'=>($case->visible_activity_at ?? $case->last_activity_at)?->toIso8601String(),
        ];
    }

    private function detail(SupportCase $case, bool $admin): array
    {
        $messages=SupportCaseMessage::query()->where('support_case_id',$case->id)->when(!$admin,fn($q)=>$q->where('is_internal',false))->orderBy('id')->get();
        $events = $admin ? SupportCaseEvent::query()->where('support_case_id', $case->id)
            ->where('event', '<>', SupportReportEvidence::CAPTURE_EVENT)->orderBy('id')->get() : collect();
        $actorIds = $messages->pluck('actor_user_id')->merge($events->pluck('actor_user_id'))->filter()->unique()->all();
        $deletedActors = User::query()->whereKey($actorIds)->where('account_status', User::STATUS_DELETED)->pluck('id')->flip();
        $attachments = $this->files->forMessages($messages->modelKeys());
        $aiReceipts = $admin ? collect() : DB::table('ai_answer_receipts')->where('user_id', $case->requester_user_id)
            ->whereIn('support_case_message_id', $messages->modelKeys())->pluck('reference', 'support_case_message_id');
        $last = $messages->last();
        $pending = !$admin && $case->channel === 'assistant'
            && !in_array($case->status, SupportCaseService::CLOSED_STATUSES, true)
            && $last?->actor_role === 'requester' ? (int) $last->id : null;
        $data=array_merge($this->summary($case),[
            'assistant_pending_message_id' => $pending,
            'description'=>$case->description,
            'requester'=>['id'=>$case->requester_user_id,'name'=>$case->requester_name_snapshot,'email'=>$case->requester_email_snapshot],
            'messages'=>$messages->map(fn(SupportCaseMessage $message)=>[
                'id'=>$message->id,
                'actor_user_id'=>$deletedActors->has($message->actor_user_id) ? null : $message->actor_user_id,
                'actor_name'=>$deletedActors->has($message->actor_user_id) ? null : $message->actor_name_snapshot,
                'actor_role'=>$message->actor_role,'is_internal'=>(bool)$message->is_internal,'body'=>$message->body,
                'client_key' => !$admin && $message->actor_role === 'requester' ? $message->client_key : null,
                'attachments'=>$attachments[$message->id] ?? [],'action_path'=>$message->action_path,
                ...($aiReceipts->has($message->id) ? ['ai_receipt'=>$aiReceipts->get($message->id)] : []),
                'created_at'=>$message->created_at?->toIso8601String(),
            ])->values(),
        ]);
        if (!$admin) {
            $data += $this->help->handoffData($case, $last);
        }
        if($admin){
            $data['events']=$events->map(fn(SupportCaseEvent $event)=>[
                'id'=>$event->id,'event'=>$event->event,
                'actor_name'=>$deletedActors->has($event->actor_user_id) ? null : $event->actor_name_snapshot,
                'from_status'=>$event->from_status,'to_status'=>$event->to_status,'metadata'=>$event->metadata,'created_at'=>$event->created_at?->toIso8601String(),
            ])->values();
        }
        if ($admin || $case->target_type === \App\Services\ReceivableFollowUpService::SOURCE_TYPE) {
            $data['target_preview'] = $this->targetPreview($case);
        }
        return $data;
    }

    private function targetPreview(SupportCase $case): ?array
    {
        if ($case->target_type === 'ai_answer' && $case->target_id) {
            $answer = DB::table('ai_answer_receipts')->where('id', $case->target_id)->first();
            return $answer ? ['type'=>'ai_answer', 'surface'=>$answer->surface, 'reference'=>$answer->reference] : null;
        }
        if ($case->target_type === \App\Services\ReceivableFollowUpService::SOURCE_TYPE && $case->target_id) {
            $due = PropertyPlatformReceivable::query()->owedBy($case->requester_user_id)->find($case->target_id);
            return $due ? [
                'type' => 'receivable_followup',
                'id' => $due->id,
                'title' => Property::query()->whereKey($due->property_id)->value('title'),
                'reference' => $due->reference,
                'status' => $due->status,
                'remaining_amount' => round(max(0, $due->amount_total - $due->amount_paid), 2),
                'currency' => $due->currency,
                'task_id' => $case->review_task_id,
            ] : null;
        }
        if ($case->reason_code === BrokerDealService::PRICE_CONFIRMATION_REASON
            && $case->target_type === 'broker_deal_outcome' && $case->target_id) {
            $deal = BrokerDealOutcome::query()->find($case->target_id);
            if (!$deal) {
                return null;
            }

            return [
                'type' => 'broker_deal_outcome',
                'id' => $deal->id,
                'closed_at_report' => $deal->snapshot['closed_at_report'] ?? false,
                'title' => $deal->snapshot['property_title'] ?? null,
                'status' => $deal->status,
                'transaction_type' => $deal->transaction_type,
                'listing_price' => $deal->snapshot['listing_price'] ?? null,
                'listing_currency' => $deal->snapshot['listing_currency'] ?? null,
                'basis_amount' => $deal->basis_amount,
                'currency' => $deal->currency,
            ];
        }
        if ($case->reason_code === 'external_listing_closure' && $case->target_type === 'property' && $case->target_id) {
            $property = Property::query()->withoutGlobalScopes()->find($case->target_id);
            return $property ? [
                'type' => 'property',
                'id' => $property->id,
                'source_thread_id' => $case->source_thread_id,
                'title' => $property->title,
                'transaction_type' => $property->purpose,
            ] : null;
        }
        if($case->kind!=='report'||!$case->target_type||!$case->target_id) return null;
        return match($case->target_type){
            'listing'=>($item=Property::query()->find($case->target_id))?['type'=>'listing','id'=>$item->id,'title'=>$item->title,'status'=>$item->status,'review_status'=>$item->review_status,'owner_user_id'=>$item->user_id]:null,
            'comment'=>($item=ListingComment::query()->find($case->target_id))?['type'=>'comment','id'=>$item->id,'body'=>$item->body,'status'=>$item->status,'property_id'=>$item->property_id,'author_user_id'=>$item->author_user_id]:null,
            'rating'=>($item=AdvertiserRating::query()->find($case->target_id))?['type'=>'rating','id'=>$item->id,'rating'=>$item->rating,'comment'=>$item->comment,'status'=>$item->status,'advertiser_user_id'=>$item->advertiser_user_id,'rater_user_id'=>$item->rater_user_id]:null,
            'advertiser'=>($item=User::query()->find($case->target_id))?['type'=>'advertiser','id'=>$item->id,'name'=>$item->name,'account_status'=>$item->account_status]:null,
            default=>null,
        };
    }

    private function assertLinkedCaseAccess(User $actor, SupportCase $case): void
    {
        if (!in_array($case->reason_code, [BrokerDealService::PRICE_CONFIRMATION_REASON, 'external_listing_closure'], true)) {
            return;
        }
        $task = SupportTask::query()
            ->where('source_type', 'support_ticket')
            ->where('source_id', $case->id)
            ->firstOrFail();

        $actingAsAgent = (int)$task->assigned_to_user_id === (int)$actor->id
            && !empty($task->metadata['manager_agent_mode']);
        $visible = $this->tasks->taskFor($actor, (int)$task->id, $actingAsAgent);
        $this->tasks->assertTaskOwnership($actor, $visible);
    }
}
