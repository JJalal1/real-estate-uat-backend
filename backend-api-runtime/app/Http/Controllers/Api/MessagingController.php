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
use App\Models\User;
use App\Models\UserNotification;
use App\Services\AuditLogService;
use App\Services\DirectConversationService;
use App\Services\SupportCaseService;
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
        [$message,$created,$context]=DB::transaction(function()use($thread,$user,$body,$clientId,$validated): array {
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
                    if (!$existing || $existing->body !== $body) throw new ConflictHttpException('Message key is already bound to another message.');
                    return [$existing, false, $context];
                }
            }
            $otherId = $thread->participants()->where('user_id','<>',$user->id)->value('user_id');
            abort_unless($otherId, 409);
            app(UserMessagingBlockService::class)->assertCanSend($user->id,(int)$otherId);
            if ($explicit && $propertyId !== null) {
                abort_unless(Property::publiclyVisible()->whereKey($propertyId)->whereIn('user_id', [$user->id, $otherId])->exists(), 409);
            }
            $context ??= $this->direct->open($user, User::findOrFail($otherId), null);
            $message=PrivateMessage::query()->create([
                'thread_id'=>$context->id,'sender_user_id'=>$user->id,'sender_name_snapshot'=>$user->name,'client_message_id'=>$clientId,
                'body'=>$body,'created_at'=>now(),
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
            'reason' => ['required', Rule::in(['abuse','fraud','privacy','harassment','spam','other'])],
            'details' => ['required','string','min:5','max:5000'],
            'attachment' => \App\Services\SupportCaseFiles::RULES,
        ]);
        $files = app(\App\Services\SupportCaseFiles::class);
        $case = $files->withUpload($request->file('attachment'), function () use ($files, $thread, $user, $v, $request): array {
            $this->advisoryLock('conversation-report:'.$thread->id.':'.$user->id);
            $duplicate = ConversationReport::query()->where('thread_id', $thread->id)->where('reporter_user_id', $user->id)
                ->whereIn('status', ['open', 'under_review'])->first();
            if ($duplicate) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'code' => 'report_already_received',
                    'message' => 'وصل بلاغك سابقًا ويمكنك متابعته من الدعم.',
                    'data' => $this->reportSummary($duplicate) + [
                        'reference' => SupportCase::query()->whereKey($duplicate->support_case_id)->value('reference'),
                    ],
                ], 409));
            }
            $priority = in_array($v['reason'], ['abuse','fraud','privacy'], true) ? 'high' : 'normal';
            $case = $this->support->create($user, 'report', 'بلاغ عن محادثة', trim($v['details']),
                'conversation_thread', $thread->id, $v['reason'], $priority, $request);
            $report = ConversationReport::query()->create([
                'thread_id'=>$thread->id,'support_case_id'=>$case->id,'reporter_user_id'=>$user->id,
                'reporter_name_snapshot'=>$user->name,'reason_code'=>$v['reason'],'details'=>trim($v['details']),'status'=>'open',
            ]);
            $this->audit->record($user,'messages.conversation_reported',$report,[
                'thread_id'=>$thread->id,'support_case_id'=>$case->id,'reason'=>$v['reason'],
            ],$request);

            return [$case, $files->lastMessage($case)];
        });
        $report = ConversationReport::query()->where('support_case_id', $case->id)->firstOrFail();

        return response()->json(['message'=>'تم إرسال البلاغ للدعم.', 'data'=>$this->reportSummary($report) + ['reference'=>$case->reference]], 201);
    }

    public function adminReports(Request $request): JsonResponse
    {
        $validated=$request->validate([
            'status'=>['nullable',Rule::in(['open','under_review','resolved','dismissed'])],
            'page'=>['sometimes','integer','min:1'],
            'per_page'=>['sometimes','integer','between:1,200'],
        ]);
        $tasks = app(\App\Services\SupportTaskService::class);
        $caseIds = $tasks->scopedCaseTasks($request->user())->where('source_type', 'report')->select('source_id');
        $fallback = $tasks->canAccessFallbackScope($request->user());
        $page=ConversationReport::query()->with('thread.property:id,user_id,title,status,availability_status,availability_notified_at')
            ->where(fn ($query) => $query->whereIn('support_case_id', $caseIds)
                ->when($fallback, fn ($scoped) => $scoped->orWhereNull('support_case_id')))
            ->when($validated['status']??null,fn($q,$v)=>$q->where('status',$v))->latest('id')
            ->paginate((int)($validated['per_page']??200),['*'],'page',(int)($validated['page']??1));
        return response()->json(['data'=>$page->getCollection()->map(fn(ConversationReport $r)=>$this->reportSummary($r))->values(),'meta'=>[
            'current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),
            'per_page'=>$page->perPage(),'total'=>$page->total(),
        ]]);
    }

    public function adminOpenReportedContent(Request $request, ConversationReport $report): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        abort_unless(in_array($report->status,['open','under_review'],true),409,'Only active complaints can authorize private conversation access.');
        $this->assertReportScope($actor, $report);
        $thread=MessageThread::query()->with(['property:id,user_id,title,status,availability_status,availability_notified_at','participants'])->findOrFail($report->thread_id);
        if($report->status==='open')$report->forceFill(['status'=>'under_review'])->save();
        PrivateMessageAccessEvent::query()->create(['conversation_report_id'=>$report->id,'thread_id'=>$thread->id,'actor_user_id'=>$actor->id,'actor_name_snapshot'=>$actor->name,'action'=>'opened_reported_private_content','created_at'=>now()]);
        $this->audit->record($actor,'conversations.private_content_opened',$report,['thread_id'=>$thread->id,'support_case_id'=>$report->support_case_id,'workflow'=>'conversation_complaint'],$request,$report->reporter_user_id);
        $messages=PrivateMessage::query()->where('thread_id',$thread->id)->orderByDesc('id')->limit(500)->get()->sortBy('id')->values();
        return response()->json(['data'=>[
            'report'=>$this->reportSummary($report->fresh()),
            'thread'=>['id'=>$thread->id,'context_type'=>str_starts_with((string)$thread->conversation_key,'broker:')?'broker':'property','property_id'=>$thread->property_id,'property_title'=>$thread->property?->title,'participants'=>$thread->participants->map(fn($p)=>['user_id'=>$p->user_id,'name'=>$p->user_name_snapshot])->values()],
            'messages'=>$messages->map(fn(PrivateMessage $m)=>['id'=>$m->id,'sender_user_id'=>$m->sender_user_id,'sender_name'=>$m->sender_name_snapshot,'body'=>$m->body,'created_at'=>$m->created_at?->toIso8601String()])->values(),
        ]]);
    }

    public function adminResolveReport(Request $request, ConversationReport $report): JsonResponse
    {
        /** @var User $actor */ $actor=$request->user();
        $validated=$request->validate(['status'=>['required',Rule::in(['resolved','dismissed'])],'resolution_note'=>['required','string','min:3','max:1000']]);
        $closed=DB::transaction(function()use($report,$actor,$validated,$request): ConversationReport {
            $case = $report->support_case_id ? SupportCase::query()->lockForUpdate()->find($report->support_case_id) : null;
            $locked=ConversationReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();
            $this->assertReportScope($actor, $locked);
            if(!in_array($locked->status,['open','under_review'],true))throw new ConflictHttpException('Conversation complaint is already closed.');
            $locked->forceFill(['status'=>$validated['status'],'resolved_by_user_id'=>$actor->id,'resolved_by_name_snapshot'=>$actor->name,'resolution_note'=>trim($validated['resolution_note']),'resolved_at'=>now()])->save();
            if($case&&!in_array($case->status,SupportCaseService::CLOSED_STATUSES,true)) {
                $this->support->setStatus(
                    $actor,$case,$validated['status'],$request,trim($validated['resolution_note']),
                );
            }
            return $locked;
        });
        $this->notifications->create((int)$closed->reporter_user_id,'conversation_report_closed','تم تحديث بلاغ المحادثة','تم إغلاق بلاغ المحادثة داخل مركز الدعم.',$closed->support_case_id?'support_case':'message_thread',(int)($closed->support_case_id?:$closed->thread_id),['status'=>$validated['status'],'report_id'=>$closed->id]);
        $this->audit->record($actor,'messages.conversation_report_closed',$closed,['status'=>$validated['status'],'thread_id'=>$closed->thread_id],$request,$closed->reporter_user_id);
        return response()->json(['message'=>'Conversation complaint closed.','data'=>$this->reportSummary($closed)]);
    }

    private function assertReportScope(User $actor, ConversationReport $report): void
    {
        $tasks = app(\App\Services\SupportTaskService::class);
        if ($report->support_case_id === null) {
            abort_unless($tasks->canAccessFallbackScope($actor), 404);
            return;
        }
        $task = $tasks->caseTaskInTeam($actor, SupportCase::query()->findOrFail($report->support_case_id));
        $tasks->assertTaskOwnership($actor, $task);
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
            'property_status'=>$thread->property?->status === 'published' && !$thread->property->isPubliclyAvailable() ? 'unavailable' : $thread->property?->status,
            'can_manage_customer'=>$canManageCustomer,
            'customer_stage_classification_v2'=>$canManageCustomer,
            'lead_stage'=>$canManageCustomer ? $thread->lead_stage : 'new',
            'other_user'=>['id'=>$other?->user_id,'name'=>$other?->user?->name??$other?->user_name_snapshot??'مستخدم','avatar_url'=>$other?->user?->publicAvatarUrl()],
            'can_call_advertiser'=>$canSend && ($thread->property?->isPubliclyAvailable() ?? false) && (int)($thread->property?->user_id??0)!==(int)$user->id,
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
