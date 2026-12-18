<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConversationReport;
use App\Models\MessageThread;
use App\Models\MessageThreadParticipant;
use App\Models\PrivateMessage;
use App\Models\PrivateMessageAccessEvent;
use App\Models\Property;
use App\Models\SupportCase;
use App\Models\SupportReportGroup;
use App\Models\SupportTask;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AuditLogService;
use App\Services\DirectConversationService;
use App\Services\SupportCaseFiles;
use App\Services\SupportCaseService;
use App\Services\SupportReportEvidence;
use App\Services\SupportReportGroups;
use App\Services\UserMessagingBlockService;
use App\Services\UserNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class MessagingController extends Controller
{
    use \App\Http\Controllers\Concerns\SerializesPropertyCards;

    private const MESSAGE_PAGE_SIZE = 100;
    private const TYPING_TTL_SECONDS = 5;
    private const CONTEXT_RELATIONS = ['property.user:id,support_publication_hold_case_id', 'participants.user.accountVerificationProfile'];

    public function __construct(
        private readonly DirectConversationService $direct,
        private readonly AuditLogService $audit,
        private readonly SupportCaseService $support,
        private readonly UserNotificationService $notifications,
    ) {}

    public function threads(Request $request): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $data=$request->validate([
            'page'=>['sometimes','integer','min:1'],
            'per_page'=>['sometimes','integer','between:1,250'],
            'unread_only'=>['sometimes','boolean'],
        ]);
        $eligible = MessageThread::query()->whereHas('participants', fn ($q) => $q->where('user_id', $user->id))
            ->selectRaw('0 AS is_managed_customer');
        $page = $this->direct->page($eligible, $user, (int) ($data['per_page'] ?? 250), $request->boolean('unread_only'), $request->boolean('unified'));
        $rows = $page->getCollection();
        $contexts = MessageThread::with(self::CONTEXT_RELATIONS)->whereIn('id', $rows->pluck('id'))->get()->keyBy('id');
        $latest = PrivateMessage::whereIn('id', $rows->pluck('latest_message_id')->filter())->get()->keyBy('id');
        $others = $contexts->flatMap(fn ($t) => $t->participants->pluck('user_id'))->reject(fn ($id) => (int) $id === (int) $user->id);
        $request->attributes->set('direct_block_states', app(UserMessagingBlockService::class)->statesFor($user->id, $others->unique()->all()));
        $this->loadPreviews($contexts->pluck('property_id')->filter()->all());
        return response()->json(['data'=>$rows->map(fn ($row) => $this->threadSummary(
            $contexts->get($row->id), $user, $latest->get($row->latest_message_id), (int) $row->unread_count, true
        ))->values(),'meta'=>[
            'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'per_page'=>$page->perPage(),'total'=>$page->total(),
        ]]);
    }

    public function startForProperty(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        abort_unless($property->isPubliclyVisible(),404);
        if((int)$property->user_id===(int)$user->id) throw ValidationException::withMessages(['property_id'=>['You cannot start a conversation with yourself.']]);
        $owner=User::query()->findOrFail((int)$property->user_id);
        abort_unless($owner->isActive(),409,'The advertiser is unavailable.');
        $thread = DB::transaction(function () use ($property, $user, $owner) {
            app(UserMessagingBlockService::class)->assertCanSend($user->id, $owner->id);
            $current = Property::query()->lockForUpdate()->findOrFail($property->id);
            abort_unless($current->isPubliclyVisible() && (int) $current->user_id === (int) $owner->id, 409);
            return $this->direct->open($user, $owner, (int) $current->id);
        });
        $created = $thread->wasRecentlyCreated && (!$request->boolean('unified') || $thread->direct_thread_id === null);
        $this->audit->record($user,'messages.thread_opened',$thread,['property_id'=>$property->id],$request,$owner->id);
        return response()->json(['message'=>'Conversation ready.','data'=>$this->threadSummary($thread,$user)],$created?201:200);
    }

    public function startForBroker(Request $request, User $broker): JsonResponse
    {
        $actor=$request->user();
        abort_unless($actor->isActive(),403);
        if ((int)$actor->id === (int)$broker->id) throw ValidationException::withMessages(['broker'=>['لا يمكنك محادثة نفسك.']]);
        $thread = DB::transaction(function () use ($actor, $broker) {
            app(UserMessagingBlockService::class)->assertCanSend($actor->id, $broker->id);
            User::query()->whereIn('id', [$actor->id, $broker->id])->orderBy('id')->lockForUpdate()->get();
            abort_unless(app(\App\Services\BrokerRankingService::class)->query()->where('users.id', $broker->id)->exists(), 404);
            return $this->direct->open($actor, $broker, null);
        });
        $created = $thread->wasRecentlyCreated && (!$request->boolean('unified') || $thread->direct_thread_id === null);
        $this->audit->record($actor,'messages.broker_thread_opened',$thread,[],$request,$broker->id);
        return response()->json(['message'=>'المحادثة جاهزة.','data'=>$this->threadSummary($thread,$actor)],$created?201:200);
    }

    public function show(Request $request, MessageThread $thread): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $this->participant($thread, $user);
        $validated = $request->validate(['before_id'=>['nullable','integer','min:1'], 'property_id'=>['nullable','integer','min:1']]);
        $beforeId = isset($validated['before_id']) ? (int) $validated['before_id'] : null;
        $contexts = $this->direct->contexts($thread, $user, $request->boolean('unified'))->get(['id', 'property_id'])->keyBy('id');
        $rows = PrivateMessage::whereIn('thread_id', $contexts->keys())
            ->when($beforeId, fn ($q, $id) => $q->where('id', '<', $id))
            ->orderByDesc('id')->limit(self::MESSAGE_PAGE_SIZE + 1)->get();
        $context = $thread;
        if (isset($validated['property_id'])) {
            $context = $contexts->firstWhere('property_id', (int) $validated['property_id']);
            abort_unless($context, 404);
        } elseif ($request->boolean('unified') && $thread->directId() === (int) $thread->id) {
            $context = $this->direct->listingContext($thread, $user) ?? $thread;
        }
        $context = MessageThread::with(self::CONTEXT_RELATIONS)->findOrFail($context->id);
        $pageContexts = $contexts->only($rows->pluck('thread_id')->all());
        $this->loadPreviews($pageContexts->pluck('property_id')->push($context->property_id)->filter()->all());
        $hasMore=$rows->count()>self::MESSAGE_PAGE_SIZE;
        $messages=$rows->take(self::MESSAGE_PAGE_SIZE)->sortBy('id')->values();

        if($beforeId===null){
            $latestId=$messages->last()?->id;
            $this->markContextsRead($contexts->keys()->all(), $user, $latestId);
        }

        return response()->json(['data'=>[
            'thread'=>$this->threadSummary($context,$user),
            'messages'=>$messages->map(fn(PrivateMessage $m)=>$this->messageData($m,$user,$contexts->get($m->thread_id)?->property_id))->values(),
            'pagination'=>[
                'has_more'=>$hasMore,
                'next_before_id'=>$hasMore?$messages->first()?->id:null,
            ],
        ]]);
    }

    public function typing(
        Request $request,
        MessageThread $thread,
        UserMessagingBlockService $blocks,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $this->participant($thread, $user);
        $userId = (int) $user->id;
        $otherId = $thread->participants()->where('user_id', '<>', $userId)->value('user_id');
        $canSignal = $otherId !== null && $blocks->canSend($userId, (int) $otherId);

        if ($request->isMethod('post')) {
            $request->validate(['typing' => ['required', 'boolean']]);
            $key = $this->typingKey($request->boolean('unified') ? $thread->directId() : (int) $thread->id, $userId);
            if ($request->boolean('typing')) {
                abort_unless($canSignal, 403, 'لا يمكن إرسال إشارات الكتابة في هذه المحادثة حاليًا.');
                Cache::put($key, true, self::TYPING_TTL_SECONDS);
            } else {
                Cache::forget($key);
            }
        }

        return response()->json(['data' => [
            ...($request->boolean('unified') ? ['last_message_id' => PrivateMessage::whereIn('thread_id', $this->direct->contexts($thread, $user)->select('id'))->max('id')] : []),
            'other_typing' => $canSignal
                && Cache::get($this->typingKey($request->boolean('unified') ? $thread->directId() : (int) $thread->id, (int) $otherId)) === true,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function send(Request $request, MessageThread $thread): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $this->participant($thread,$user);
        $validated=$request->validate([
            'body'=>['required','string','min:1','max:2000'],
            'property_id'=>['sometimes','nullable','integer','min:1'],
            'client_message_id'=>['nullable','string','min:8','max:100','regex:/^[A-Za-z0-9._:-]+$/'],
        ]);
        $body=trim((string)$validated['body']);
        if($body==='')throw ValidationException::withMessages(['body'=>['Message body cannot be blank.']]);
        $clientId=isset($validated['client_message_id'])?trim((string)$validated['client_message_id']):null;
        if($clientId!==null && str_starts_with($clientId,'sys-')){
            throw ValidationException::withMessages(['client_message_id'=>['هذا المعرّف محجوز لأحداث النظام.']]);
        }
        $inputHash=app(\App\Services\ContentModeration\ContentModerationService::class)->fingerprint(['body'=>$body]);
        [$message,$created,$context]=DB::transaction(function()use($request,$thread,$user,$body,$clientId,$validated,$inputHash): array {
            $explicit = array_key_exists('property_id', $validated);
            $contexts = $this->direct->contexts($thread, $user, $explicit);
            $propertyId = $explicit ? $validated['property_id'] : $thread->property_id;
            $context = $explicit ? (clone $contexts)->where('property_id', $propertyId)->first() : $thread;
            if ($propertyId !== null) abort_unless($context, 404);
            if ($clientId) {
                $this->advisoryLock('message-send:'.$thread->directId().':'.$user->id.':'.$clientId);
                $duplicates = PrivateMessage::whereIn('thread_id', (clone $contexts)->select('id'))
                    ->where('sender_user_id',$user->id)->where('client_message_id',$clientId)->get();
                if ($duplicates->isNotEmpty()) {
                    $existing = $context ? $duplicates->firstWhere('thread_id', $context->id) : null;
                    if (!$existing || ($existing->body !== $body && (!$existing->moderation_input_hash || !hash_equals($existing->moderation_input_hash,$inputHash)))) throw new ConflictHttpException('Message key is already bound to another message.');
                    return [$existing, false, $context];
                }
            }
            $otherId = $thread->participants()->where('user_id','<>',$user->id)->value('user_id');
            abort_unless($otherId, 409);
            app(UserMessagingBlockService::class)->assertCanSend($user->id,(int)$otherId);
            if ($explicit && $propertyId !== null) {
                abort_unless(Property::publiclyVisible()->whereKey($propertyId)->whereIn('user_id', [$user->id, $otherId])->exists(), 409);
            }
            $body=app(\App\Services\ContentModeration\ContentModerationWriteService::class)->guard($request,'private_message',['body'=>$body])['body'];
            $context ??= $this->direct->open($user, User::findOrFail($otherId), null);
            $message=PrivateMessage::query()->create([
                'thread_id'=>$context->id,'sender_user_id'=>$user->id,'sender_name_snapshot'=>$user->name,'client_message_id'=>$clientId,
                'body'=>$body,'moderation_input_hash'=>$inputHash,'created_at'=>now(),
            ]);
            $context->forceFill(['last_message_at'=>now()])->save();
            return [$message,true,$context];
        });
        if($created){
            try {
                Cache::forget($this->typingKey($thread->directId(), (int) $user->id));
                if ($context->directId() !== (int) $context->id) Cache::forget($this->typingKey((int) $context->id, (int) $user->id));
            } catch (\Throwable $error) {
                // The message has committed. The short-lived signal can expire on its own.
                report($error);
            }
            $recipients=MessageThreadParticipant::query()->where('thread_id',$thread->id)->where('user_id','<>',$user->id)->pluck('user_id');
            foreach($recipients as $recipientId){
                $this->notifications->create((int)$recipientId,'message_received','رسالة جديدة من '.$user->name,'لديك رسالة جديدة داخل التطبيق.','message_thread',$context->id,['thread_id'=>$context->id,'canonical_thread_id'=>$context->directId(),'message_id'=>$message->id,'property_id'=>$context->property_id]);
            }
            $this->audit->record($user,'messages.message_sent',$thread,['message_id'=>$message->id,'recipient_count'=>$recipients->count(),'client_message_id'=>$clientId],$request);
        }
        return response()->json(['message'=>$created?'Message sent.':'Message already delivered.','data'=>$this->messageData($message,$user,$context->property_id)],$created?201:200);
    }


    public function startExternalCall(Request $request, MessageThread $thread): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $this->participant($thread,$user);
        $validated = $request->validate(['property_id'=>['nullable','integer','min:1']]);
        if (isset($validated['property_id'])) $thread = $this->direct->contexts($thread, $user)->where('property_id', $validated['property_id'])->firstOrFail();
        $property=Property::query()->withoutGlobalScopes()->findOrFail((int)$thread->property_id);
        abort_unless($property->isPubliclyVisible(),409,'لا يمكن بدء اتصال جديد لهذا الإعلان.');
        abort_if((int)$property->user_id===(int)$user->id,403,'المعلن لا يستخدم هذا الإجراء للاتصال بنفسه.');
        abort_unless($thread->participants()->where('user_id', $property->user_id)->exists(), 404);

        $advertiser=User::query()->findOrFail((int)$property->user_id);
        abort_unless($advertiser->isActive(),409,'المعلن غير متاح حالياً.');

        abort_unless(app(\App\Services\UserMessagingBlockService::class)->canSend($user->id,$advertiser->id),403,'التواصل الجديد غير متاح حاليًا.');
        $phone=trim((string)$property->contact_phone);
        $source='listing_phone';
        if($phone===''){
            $phone=trim((string)$property->contact_whatsapp);
            $source='listing_whatsapp';
        }
        if($phone===''){
            $phone=trim((string)$advertiser->phone);
            $source='account_phone';
        }
        abort_if($phone==='',409,'لا يوجد رقم اتصال متاح لهذا المعلن.');

        $message=DB::transaction(function()use($thread,$user): PrivateMessage {
            foreach (MessageThreadParticipant::query()->where('thread_id',$thread->id)->where('user_id','<>',$user->id)->pluck('user_id') as $otherId) {
                app(\App\Services\UserMessagingBlockService::class)->assertCanSend($user->id,(int)$otherId);
            }
            $message=PrivateMessage::query()->create([
                'thread_id'=>$thread->id,
                'sender_user_id'=>$user->id,
                'sender_name_snapshot'=>$user->name,
                'client_message_id'=>'sys-call:'.Str::uuid()->toString(),
                'body'=>'بدأ اتصالاً هاتفياً بالمعلن.',
                'created_at'=>now(),
            ]);
            $thread->forceFill(['last_message_at'=>now()])->save();
            return $message;
        });

        $this->notifications->create(
            (int)$property->user_id,
            'external_call_started',
            'محاولة اتصال جديدة',
            'بدأ '.$user->name.' اتصالاً هاتفياً بخصوص '.$property->title.'.',
            'message_thread',
            $thread->id,
            ['thread_id'=>$thread->id,'property_id'=>$property->id],
        );
        $this->audit->record($user,'messages.external_call_started',$thread,[
            'message_id'=>$message->id,
            'property_id'=>$property->id,
            'advertiser_user_id'=>$property->user_id,
            'contact_source'=>$source,
        ],$request,$property->user_id);
        return response()->json(['data'=>[
            'phone'=>$phone,
            'message'=>$this->messageData($message,$user,$property->id),
        ]]);
    }

    public function markRead(Request $request, MessageThread $thread): JsonResponse
    {
        /** @var User $user */ $user=$request->user();
        $this->participant($thread, $user);
        $ids = $this->direct->contexts($thread, $user, $request->boolean('unified'))->pluck('id')->all();
        $latest = PrivateMessage::whereIn('thread_id', $ids)->max('id');
        $this->markContextsRead($ids, $user, $latest);
        return response()->json(['message'=>'Conversation marked read.']);
    }

    private function markContextsRead(array $ids, User $user, ?int $latestId): void
    {
        DB::transaction(function () use ($ids, $user, $latestId) {
            if ($latestId) {
                $marker = "(SELECT MAX(id) FROM private_messages m WHERE m.thread_id=message_thread_participants.thread_id AND m.id<=".(int) $latestId.")";
                MessageThreadParticipant::whereIn('thread_id', $ids)->where('user_id', $user->id)
                    ->whereRaw("COALESCE(last_read_message_id, 0) < {$marker}")
                    ->update(['last_read_message_id' => DB::raw($marker), 'last_read_at' => now()]);
            }
            UserNotification::where('user_id', $user->id)->where('entity_type', 'message_thread')
                ->whereIn('entity_id', $ids)->whereNull('read_at')->update(['read_at' => now()]);
        });
    }

    public function report(Request $request, MessageThread $thread): JsonResponse
    {
        $user = $request->user();
        $this->participant($thread, $user);
        $v = $request->validate([
            'reason' => ['required', Rule::in(['abuse','fraud','privacy','harassment','spam','impersonation','extortion','threat',
                'dangerous_content','child_safety','intellectual_property','other'])],
            'details' => ['required','string','min:5','max:5000'],
            'message_id' => ['nullable', 'integer', 'min:1'],
            'attachment' => SupportCaseFiles::RULES,
        ]);
        $files = app(SupportCaseFiles::class);
        $case = $files->withUpload($request->file('attachment'), function () use ($files, $thread, $user, $v, $request): array {
            $targetId = $thread->participants()->where('user_id', '<>', $user->id)->value('user_id');
            $target = User::query()->lockForUpdate()->findOrFail($targetId);
            $message = null;
            $context = $thread;
            if (isset($v['message_id'])) {
                $contexts = $this->direct->contexts($thread, $user)
                    ->whereHas('participants', fn ($participant) => $participant->where('user_id', $target->id))
                    ->has('participants', '=', 2);
                $message = PrivateMessage::query()->whereIn('thread_id', (clone $contexts)->select('id'))
                    ->where('sender_user_id', $target->id)->findOrFail($v['message_id']);
                abort_if(str_starts_with((string) $message->client_message_id, 'sys-'), 404);
                $context = $contexts->findOrFail($message->thread_id);
            }

            $duplicate = $this->activeReport($context, $user, $target, $message?->id);
            if ($duplicate !== null) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'code' => 'report_already_received',
                    'message' => 'وصل بلاغك سابقًا.',
                    'reference' => SupportCase::query()->whereKey($duplicate->support_case_id)->value('reference'),
                ], 409)->header('Cache-Control', 'private, no-store'));
            }
            $priority = in_array($v['reason'], ['abuse','fraud','privacy'], true) ? 'high' : 'normal';
            $subject = $message ? 'بلاغ عن رسالة' : 'بلاغ عن محادثة';
            $snapshot = SupportReportEvidence::captureConversation($context, $message);
            $case = $this->support->create($user, 'report', $subject, trim($v['details']),
                'conversation_thread', $context->id, $v['reason'], $priority, $request,
                contextPropertyId: $context->property_id);
            SupportReportEvidence::store($case, $snapshot);
            app(SupportReportGroups::class)->register($case, $target);
            $report = ConversationReport::query()->create([
                'thread_id'=>$context->id,'support_case_id'=>$case->id,'reported_message_id'=>$message?->id,'reporter_user_id'=>$user->id,
                'reporter_name_snapshot'=>$user->name,'reason_code'=>$v['reason'],'details'=>trim($v['details']),'status'=>'open',
            ]);
            $this->audit->record($user,'messages.conversation_reported',$report,[
                'thread_id'=>$context->id,'support_case_id'=>$case->id,'reason'=>$v['reason'],
                'message_id' => $message?->id,
            ],$request);

            return [$case, $files->lastMessage($case)];
        });
        return response()->json(['message' => 'تم إرسال البلاغ.', 'reference' => $case->reference], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function adminOpenReportedContent(Request $request, ConversationReport $report): JsonResponse
    {
        $actor = $request->user();
        $input = $request->validate([
            'purpose' => [Rule::requiredIf(config('ugc_policy.require_private_evidence_purpose')),
                'nullable', Rule::in(['report_review'])],
            'appeal_case_id' => ['sometimes', 'integer', 'min:1'],
        ]);
        if (isset($input['appeal_case_id'])) {
            return $this->openPrivateAppealEvidence($request, $actor, $report, (int) $input['appeal_case_id']);
        }
        $data = DB::transaction(function () use ($actor, $report, $request, $input): ?array {
            $case = SupportCase::query()->findOrFail($report->support_case_id);
            abort_unless($case->kind === 'report' && $case->target_type === 'conversation_thread' && $case->report_group_id, 404);

            // Match the lock order used by report closure before reading or changing report status.
            $group = SupportReportGroup::query()->lockForUpdate()->findOrFail($case->report_group_id);
            $task = SupportTask::query()->where('source_type', 'report')->where('source_id', $group->id)
                ->lockForUpdate()->firstOrFail();
            app(SupportReportGroups::class)->assertEvidenceAccess($actor, $case, $task);
            $lockedReport = ConversationReport::query()->where('support_case_id', $case->id)
                ->where('thread_id', $case->target_id)->lockForUpdate()->findOrFail($report->id);
            if ($group->closed_at !== null) {
                SupportReportEvidence::repairClosedReport($lockedReport, $group, $task);
                return null;
            }
            if (!$task->isActive() || !in_array($lockedReport->status, ['open', 'under_review'], true)) return null;

            $thread = MessageThread::query()->with(['property:id,title', 'participants'])->findOrFail($lockedReport->thread_id);
            $content = SupportReportEvidence::conversationContent($case, $lockedReport, $thread);
            if ($lockedReport->status === 'open') {
                $lockedReport->forceFill(['status' => 'under_review'])->save();
            }
            PrivateMessageAccessEvent::query()->create([
                'conversation_report_id' => $lockedReport->id,
                'thread_id' => $thread->id,
                'actor_user_id' => $actor->id,
                'actor_name_snapshot' => $actor->name,
                'action' => 'opened_reported_private_content',
                'created_at' => now(),
            ]);
            $this->audit->record($actor, 'conversations.private_content_opened', $lockedReport, [
                'thread_id' => $thread->id,
                'support_case_id' => $case->id,
                'workflow' => 'conversation_complaint',
                'purpose' => $input['purpose'] ?? 'report_review',
                'message_id' => $content['evidence']['message_id'],
            ], $request, $lockedReport->reporter_user_id);

            return [
                'report' => $this->reportSummary($lockedReport->setRelation('thread', $thread)),
                'thread' => [
                    'id' => $thread->id,
                    'context_type' => str_starts_with((string) $thread->conversation_key, 'broker:') ? 'broker' : 'property',
                    'property_id' => $thread->property_id,
                    'property_title' => $thread->property?->title,
                    'participants' => $thread->participants->map(fn ($participant) => [
                        'user_id' => $participant->user_id,
                        'name' => $participant->user_name_snapshot,
                    ])->values(),
                ],
                ...$content,
            ];
        }, 3);

        // Commit any repair before returning a conflict for the already closed group.
        abort_if($data === null, 409, 'مراجعة البلاغات مغلقة.');
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function openPrivateAppealEvidence(Request $request, User $actor, ConversationReport $report, int $appealId): JsonResponse
    {
        $data = DB::transaction(function () use ($request, $actor, $report, $appealId): array {
            $appeal = SupportCase::query()->lockForUpdate()->findOrFail($appealId);
            $task = app(\App\Services\SupportTaskService::class)->assertCaseAccess($actor, $appeal);
            $source = app(SupportReportGroups::class)->privateAppealReport($actor, $task, $appeal);
            abort_unless($source?->is($report), 404);
            $case = SupportCase::query()->findOrFail($source->support_case_id);
            abort_unless($case->events()->where('event', SupportReportEvidence::CAPTURE_EVENT)
                ->whereNotNull('metadata->encrypted_snapshot')->exists(), 409, 'لم يعد الدليل المحفوظ متاحًا.');
            $thread = MessageThread::query()->findOrFail($source->thread_id);
            $content = SupportReportEvidence::conversationContent($case, $source, $thread);
            $messages = array_values(array_filter($content['messages'], fn (array $message): bool =>
                (int) $message['id'] === (int) $source->reported_message_id
                && (int) $message['sender_user_id'] === (int) $appeal->requester_user_id));
            abort_unless($content['evidence']['mode'] === 'message' && count($messages) === 1, 409, 'لم يعد الدليل المحفوظ متاحًا.');

            PrivateMessageAccessEvent::query()->create([
                'conversation_report_id' => $source->id, 'thread_id' => $thread->id,
                'actor_user_id' => $actor->id, 'actor_name_snapshot' => $actor->name,
                'action' => 'opened_appeal_private_content', 'created_at' => now(),
            ]);
            $this->audit->record($actor, 'conversations.private_content_opened', $source, [
                'support_case_id' => $appeal->id, 'workflow' => 'moderation_appeal',
                'purpose' => 'report_review', 'message_id' => $source->reported_message_id,
            ], $request, $appeal->requester_user_id);

            return ['evidence' => $content['evidence'], 'messages' => $messages];
        }, 3);

        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    private function activeReport(MessageThread $thread, User $reporter, User $target, ?int $messageId): ?ConversationReport
    {
        $existing = ConversationReport::query()->where('thread_id', $thread->id)->where('reporter_user_id', $reporter->id)
            ->where('reported_message_id', $messageId)->whereIn('status', ['open', 'under_review'])->first();
        if ($existing === null) return null;

        $groupId = $existing->support_case_id === null ? null : SupportCase::query()
            ->where('kind', 'report')->where('target_type', 'conversation_thread')->where('target_id', $thread->id)
            ->whereKey($existing->support_case_id)->value('report_group_id');
        if ($groupId === null) return $existing;

        // Intake has already locked the target account. Match the closure lock order.
        $group = SupportReportGroup::query()->where('reported_user_id', $target->id)
            ->whereNotNull('closed_at')->lockForUpdate()->find($groupId);
        if ($group === null) return $existing;
        $task = SupportTask::query()->where('source_type', 'report')->where('source_id', $group->id)
            ->lockForUpdate()->first();
        if ($task === null) return $existing;

        $locked = ConversationReport::query()->lockForUpdate()->findOrFail($existing->id);
        SupportReportEvidence::repairClosedReport($locked, $group, $task);

        return in_array($locked->status, ['open', 'under_review'], true) ? $locked : null;
    }

    private function participant(MessageThread $thread, User $user): MessageThreadParticipant
    {
        $participant=MessageThreadParticipant::query()->where('thread_id',$thread->id)->where('user_id',$user->id)->first();
        abort_unless($participant,404);return $participant;
    }

    private function typingKey(int $threadId, int $userId): string
    {
        return 'message-typing:'.hash('sha256', $threadId.':'.$userId);
    }

    private function threadSummary(MessageThread $thread, User $user, ?PrivateMessage $latest=null, ?int $unread=null, bool $preloaded=false): array
    {
        $thread->loadMissing(self::CONTEXT_RELATIONS);
        $other=$thread->participants->first(fn($p)=>(int)$p->user_id!==(int)$user->id);
        if (!$preloaded) {
            $contexts = $this->direct->contexts($thread, $user, request()->boolean('unified'));
            $latest = PrivateMessage::whereIn('thread_id', (clone $contexts)->select('id'))->latest('id')->first();
            $unread = DB::query()->fromSub($contexts->selectSub($this->direct->unreadMessages($user)->selectRaw('COUNT(*)'), 'count_unread'), 'counts')->sum('count_unread');
        }
        $blocks=app(\App\Services\UserMessagingBlockService::class);
        $state=$other?(request()->attributes->get('direct_block_states', [])[(int)$other->user_id] ?? $blocks->statesFor($user->id,[(int)$other->user_id])[(int)$other->user_id]):['can_send'=>false,'blocked_by_me'=>false];
        $canSend=$state['can_send'];
        $preview = $this->listingPreview($thread->property_id);
        $propertyTitle = $preview['title'] ?? ((int) $thread->property?->user_id === (int) $user->id ? $thread->property?->title : null);
        $canManageCustomer = app(\App\Services\ListingAccessService::class)->isProfessional($user)
            && (int) ($thread->property?->user_id ?? 0) === (int) $user->id
            && (int) $thread->started_by_user_id !== (int) $user->id;
        return [
            'can_send'=>(bool)$canSend,'blocked_by_me'=>$state['blocked_by_me'],
            'id'=>request()->boolean('unified') ? $thread->directId() : $thread->id,'canonical_thread_id'=>$thread->directId(),'context_thread_id'=>$thread->id,'report_thread_id'=>$latest?->thread_id ?? $thread->id,'listing_preview'=>$preview,'context_type'=>str_starts_with((string)$thread->conversation_key,'broker:')?'broker':'property','property_id'=>$thread->property_id,'property_title'=>$propertyTitle,
            'property_status'=>$thread->property?->status === 'published' && $preview === null ? 'unavailable' : $thread->property?->status,
            'can_manage_customer'=>$canManageCustomer,
            'customer_stage_classification_v2'=>$canManageCustomer,
            'lead_stage'=>$canManageCustomer ? $thread->lead_stage : 'new',
            'other_user'=>['id'=>$other?->user_id,'name'=>$other?->user?->name??$other?->user_name_snapshot??'مستخدم','avatar_url'=>$other?->user?->publicAvatarUrl()],
            'can_call_advertiser'=>$canSend && $preview !== null && (int)($thread->property?->user_id??0)!==(int)$user->id,
            'unread_count'=>(int)($unread??0),'last_message_preview'=>$latest ? mb_substr($latest->body,0,120) : null,
            'last_message_is_mine'=>$latest !== null && (int)$latest->sender_user_id === (int)$user->id,
            'last_message_at'=>($latest?->created_at ?? $thread->last_message_at)?->toIso8601String(),'created_at'=>$thread->created_at?->toIso8601String(),
        ];
    }

    private function messageData(PrivateMessage $message, User $viewer, ?int $propertyId): array
    {
        $messageType=str_starts_with((string)$message->client_message_id,'sys-call:')?'call_started':'text';
        return ['id'=>$message->id,'sender_user_id'=>$message->sender_user_id,'sender_name'=>$message->sender_name_snapshot,'client_message_id'=>$message->client_message_id,'message_type'=>$messageType,'listing_preview'=>$this->listingPreview($propertyId),'body'=>$message->body,'is_mine'=>(int)$message->sender_user_id===(int)$viewer->id,'created_at'=>$message->created_at?->toIso8601String()];
    }

    private function listingPreview(?int $id): ?array
    {
        if (!$id) return null;
        $previews = request()->attributes->get('direct_listing_previews', []);
        if (array_key_exists($id, $previews)) return $previews[$id];
        $this->loadPreviews([$id]);
        return request()->attributes->get('direct_listing_previews')[$id];
    }

    private function loadPreviews(array $ids): void
    {
        $previews = request()->attributes->get('direct_listing_previews', []);
        $missing = array_diff(array_unique($ids), array_keys($previews));
        if (!$missing) return;
        $previews += array_fill_keys($missing, null);
        $properties = Property::publiclyVisible()->whereKey($missing)->with('images')->get(['id', 'title', 'description']);
        foreach ($properties as $property) {
            $image = $property->images->first();
            $previews[$property->id] = ['id'=>(int) $property->id, 'title'=>$property->title,
                'excerpt'=>Str::limit(Str::squish(strip_tags((string) $property->description)), 120),
                'thumbnail_url'=>$image ? $this->imageUrl($image, request(), 'thumb') : null];
        }
        request()->attributes->set('direct_listing_previews', $previews);
    }

    private function reportSummary(ConversationReport $report): array
    {
        if(!$report->relationLoaded('thread'))$report->load('thread.property:id,user_id,title,status,availability_status,availability_notified_at');
        return ['id'=>$report->id,'thread_id'=>$report->thread_id,'support_case_id'=>$report->support_case_id,'property_id'=>$report->thread?->property_id,'property_title'=>$report->thread?->property?->title,'reporter_user_id'=>$report->reporter_user_id,'reporter_name'=>$report->reporter_name_snapshot,'reason_code'=>$report->reason_code,'status'=>$report->status,'resolved_by_name'=>$report->resolved_by_name_snapshot,'resolved_at'=>$report->resolved_at?->toIso8601String(),'created_at'=>$report->created_at?->toIso8601String()];
    }

    private function advisoryLock(string $key): void
    {
        if(DB::connection()->getDriverName()==='pgsql')DB::select('SELECT pg_advisory_xact_lock(hashtext(?))',[$key]);
    }
}
