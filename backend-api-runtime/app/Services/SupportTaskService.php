<?php
namespace App\Services;

use App\Models\AdvertiserRating;
use App\Models\BrokerDealOutcome;
use App\Models\ListingComment;
use App\Models\ListingReview;
use App\Models\MessageThread;
use App\Models\Property;
use App\Models\PropertyPayment;
use App\Models\SupportCase;
use App\Models\SupportCaseEvent;
use App\Models\SupportTask;
use App\Models\SupportTaskEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SupportTaskService
{
    public const ACTIVE_STATUSES = [
        'new','in_progress','waiting_user','waiting_internal','needs_followup','escalated',
    ];

    public const INBOX_STATUSES = ['new','needs_followup'];
    public const CLOSED_STATUSES = ['completed','rejected'];
    public const WORKSPACE_BUCKETS = ['assigned', 'received', 'open_tickets', 'waiting_user', 'completed', 'unreceived_overdue'];
    public const MANAGER_SCOPES = ['active', 'processing', 'intervention'];
    public const CASE_CATEGORIES = ['support_ticket', 'report', 'support_question'];
    public const RECEIVABLE_FOLLOWUP = ReceivableFollowUpService::SOURCE_TYPE;
    public const WORK_CATEGORIES = ['listing_review', 'support_ticket', 'report', 'support_question', 'payment_review', self::RECEIVABLE_FOLLOWUP];

    public function __construct(
        private readonly AuditLogService $audit,
        private readonly UserNotificationService $notifications,
    ) {}

    public function syncSources(): void
    {
        if (!Schema::hasTable('support_tasks')) return;
        $this->syncAccountVerifications();
        $this->syncListings();
        $this->syncSupportCases();
        // Payment tasks are projected immediately when proof is submitted.
    }

    public function queryFor(User $actor, array $filters): Builder
    {
        $actingAsAgent = (bool)($filters['acting_as_agent'] ?? false);
        $scope = (string)($filters['scope'] ?? 'inbox');
        $worker = $this->isSupportAgent($actor) || $actingAsAgent;
        $query = $this->visibleTaskQuery($actor, $actingAsAgent);
        if (!empty($filters['workspace_v2'])) $query->where('source_type', '!=', 'account_verification');
        $this->applyWorkspaceScope($query, $actor, $scope, $worker);

        if (!empty($filters['type'])) $query->where('source_type',$filters['type']);
        if (!empty($filters['category'])) {
            $this->filterCategory($query, $filters['category']);
        }
        if (!empty($filters['status'])) $query->where('status',$filters['status']);
        if (!empty($filters['priority'])) $query->where('priority',$filters['priority']);
        if (!empty($filters['severity'])) $query->where('severity',$filters['severity']);
        if (!empty($filters['created_from'])) $query->where('created_at','>=',Carbon::parse($filters['created_from'])->startOfDay());
        if (!empty($filters['created_to'])) $query->where('created_at','<=',Carbon::parse($filters['created_to'])->endOfDay());
        if (!empty($filters['assignee_id']) && !$this->isSupportAgent($actor) && !$actingAsAgent) {
            $query->where('assigned_to_user_id',(int)$filters['assignee_id']);
        }
        if (($filters['overdue']??false)===true) {
            if (!empty($filters['workspace_v2'])) {
                $this->filterUnreceivedOverdue($query);
            } else {
                $query->whereIn('status',self::ACTIVE_STATUSES)->whereNotNull('sla_due_at')->where('sla_due_at','<=',now());
            }
        }

        if ($scope === 'inbox') {
            $query->addSelect(['last_message_preview' => $this->latestCustomerMessage()->select('message.body')]);
        }

        return $query
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")
            ->orderByRaw('CASE WHEN sla_due_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('sla_due_at')->orderBy('created_at')
            // Keep page boundaries stable when priority and timestamps are equal.
            ->orderBy('id');
    }

    private function applyWorkspaceScope(Builder $query, User $actor, string $scope, bool $worker): void
    {
        if ($scope === 'inbox' || ($scope === 'all' && $worker)) {
            $query->whereNull('assigned_to_user_id')->whereIn('status', self::INBOX_STATUSES);
            return;
        }
        if ($scope === 'unreceived_overdue') {
            $this->filterUnreceivedOverdue($query);
            if ($worker) {
                $query->where(fn(Builder $team) => $team->whereNull('assigned_to_user_id')->orWhere('assigned_to_user_id', $actor->id));
            }
            return;
        }
        if (in_array($scope, self::MANAGER_SCOPES, true)) {
            abort_if($worker, 403);
            $query->whereIn('status', self::ACTIVE_STATUSES);
            if ($scope === 'processing') $this->filterProcessing($query);
            if ($scope === 'intervention') $this->filterIntervention($query);
            return;
        }
        if ($scope === 'all') return;

        if ($worker || in_array($scope, ['mine', 'assigned', 'received'], true)) {
            $query->where('assigned_to_user_id', $actor->id);
        }
        if ($scope === 'completed') {
            $query->whereIn('status', self::CLOSED_STATUSES);
            return;
        }

        $query->whereIn('status', self::ACTIVE_STATUSES);
        if ($scope === 'assigned' || $scope === 'received') {
            $this->filterAssignmentSource($query, $scope);
        }
        if ($scope === 'open_tickets') {
            $query->where('source_type', 'support_ticket')
                ->whereNotNull('claimed_at')->where('status', '!=', 'waiting_user');
        }
        if ($scope === 'waiting_user') $query->where('status', 'waiting_user');
    }

    private function filterProcessing(Builder $query): void
    {
        $query->whereNotNull('claimed_at')->whereNotNull('assigned_to_user_id')
            ->whereIn('status', ['in_progress', 'needs_followup']);
    }

    private function filterIntervention(Builder $query): void
    {
        $query->where(fn (Builder $cases) => $cases->where('status', 'escalated')
            ->orWhere(fn (Builder $reports) => $reports->where('source_type', 'report')->where('severity', 'critical')));
    }

    private function filterUnreceivedOverdue(Builder $query): void
    {
        $query->whereNull('claimed_at')->where('created_at', '<=', now()->subHour())
            ->whereIn('status', [...self::INBOX_STATUSES, 'in_progress']);
    }

    private function assignmentHistory(): QueryBuilder
    {
        return DB::table('support_task_events')->select('event')
            ->whereColumn('support_task_id', 'support_tasks.id')
            ->whereIn('event', ['assigned', 'released_to_inbox'])
            ->orderByDesc('id')->limit(1);
    }

    private function filterAssignmentSource(Builder $query, string $source): void
    {
        if ($source === 'received') $query->whereNotNull('claimed_at');

        $query->where(function (Builder $assignment) use ($source): void {
            $assignment->where('metadata->assignment_source', $source)->orWhere(function (Builder $legacy) use ($source): void {
                $legacy->whereNull('metadata->assignment_source');
                if ($source === 'assigned') {
                    $legacy->where($this->assignmentHistory(), '=', 'assigned');
                } else {
                    $history = $this->assignmentHistory();
                    $legacy->whereRaw('coalesce(('.$history->toSql().'), ?) != ?', [
                        ...$history->getBindings(), '', 'assigned',
                    ]);
                }
            });
        });
    }

    private function filterCategory(Builder $query, string $category): void
    {
        $query->where(fn(Builder $byCategory) => $byCategory->where('metadata->work_category', $category)
            ->orWhere(fn(Builder $default) => $default->whereNull('metadata->work_category')->where('source_type', $category)));
    }

    public function messagesFor(User $actor, bool $actingAsAgent): Builder
    {
        $message = $this->latestCustomerMessage();
        return $this->visibleTaskQuery($actor, $actingAsAgent)
            ->whereExists((clone $message)->selectRaw('1'))
            ->where(function (Builder $cases) use ($actor, $actingAsAgent): void {
                $cases->where(fn (Builder $mine) => $mine->where('assigned_to_user_id', $actor->id)
                    ->whereNotNull('claimed_at'));
                if ($this->isManager($actor) && !$actingAsAgent) $cases->orWhere('status', 'escalated');
            })
            ->addSelect(['unread_replies' => DB::table('user_notifications as n')->selectRaw('count(*)')
                ->whereColumn('n.entity_id','support_tasks.id')->where('n.entity_type','support_task')
                ->where('n.user_id',$actor->id)->where('n.type','support_requester_reply')->whereNull('n.read_at')])
            ->addSelect([
                'last_message_preview' => (clone $message)->select('message.body'),
                'last_message_at' => (clone $message)->select('message.created_at'),
                'last_message_actor_id' => (clone $message)->select('message.actor_user_id'),
                'customer_case_id' => (clone $message)->select('conversation.id'),
            ])
            ->orderByDesc('last_activity_at')->orderByDesc('id');
    }

    private function latestCustomerMessage(): QueryBuilder
    {
        return DB::table('support_case_messages as message')
            ->join('support_cases as conversation', 'conversation.id', '=', 'message.support_case_id')
            ->where('conversation.kind', 'support_ticket')
            ->where(fn ($chat) => $chat->whereNull('conversation.channel')->orWhere('conversation.channel', 'human'))
            ->where(fn ($targets) => $targets->whereNull('conversation.target_type')
                ->orWhere('conversation.target_type', '!=', 'broker_deal_outcome'))
            ->where(function ($link): void {
                $link->where(fn ($normal) => $normal
                    ->whereIn('support_tasks.source_type', ['support_ticket', 'support_question'])
                    ->whereColumn('conversation.id', 'support_tasks.source_id'))
                    ->orWhere(fn ($listing) => $listing->where('support_tasks.source_type', 'listing_review')
                        ->whereColumn('conversation.review_task_id', 'support_tasks.id'));
            })
            ->where('message.is_internal', false)
            ->latest('message.id')->limit(1);
    }

    public function reviewListingsFor(User $actor): Builder
    {
        return $this->visibleTaskQuery($actor)->where('source_type','listing_review')->select('source_id');
    }

    public function taskFor(User $actor, int $taskId, bool $actingAsAgent): SupportTask
    {
        $query = $this->visibleTaskQuery($actor, $actingAsAgent);
        if ($this->isSupportAgent($actor) || $actingAsAgent) {
            $query->where(function (Builder $visible) use ($actor): void {
                $visible->where('assigned_to_user_id', $actor->id)
                    ->orWhere(function (Builder $inbox): void {
                        $inbox->whereNull('assigned_to_user_id')->whereIn('status', self::INBOX_STATUSES);
                    });
            });
        }

        return $query->findOrFail($taskId);
    }

    protected function visibleTaskQuery(User $actor, bool $actingAsAgent = false): Builder
    {
        abort_unless($this->isSupportAgent($actor) || $this->isManager($actor), 403);
        $this->ensureWorkspaceSeeded();
        $this->ensureSupportStaffMembership($actor);
        app(SupportTeamRoutingService::class)->refreshQueuedRouting();
        $query = SupportTask::query()->with(['team:id,name_ar,is_fallback', 'governorate:id,name_ar'])
            ->select('support_tasks.*')->whereNotIn('source_type', ['contact_followup','archived_correction'])
            ->addSelect(['legacy_assignment_event' => $this->assignmentHistory()]);
        $this->applyActorTeamScope($query, $actor, $actingAsAgent);
        if ($this->isSupportAgent($actor) || ($actingAsAgent && $actor->hasRole('support_agent'))) {
            $this->applyAgentTypePermissions($query, $actor);
        }
        if ($this->isSupportAgent($actor) || $actingAsAgent) {
            $query->where(fn (Builder $visible) => $visible
                ->where('source_type', '!=', self::RECEIVABLE_FOLLOWUP)
                ->orWhere('assigned_to_user_id', $actor->id));
        } elseif (!$actor->is_platform_owner && !$actor->hasRole('super_admin') && !$actor->hasPermission('payments.review')) {
            $query->where('source_type', '!=', self::RECEIVABLE_FOLLOWUP);
        }

        return $query;
    }

    public function claim(User $actor, SupportTask $task, Request $request, bool $actingAsAgent=false): SupportTask
    {
        $this->ensureSupportStaffMembership($actor);
        $this->assertCanHandleType($actor,$task->source_type,$actingAsAgent);
        $this->assertTaskInActorScope($actor,$task,$actingAsAgent);
        return DB::transaction(function()use($actor,$task,$request,$actingAsAgent):SupportTask{
            User::query()->lockForUpdate()->findOrFail($actor->id);
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskInActorScope($actor,$locked,$actingAsAgent);
            if ($locked->source_type === self::RECEIVABLE_FOLLOWUP) {
                abort_unless((int) $locked->assigned_to_user_id === (int) $actor->id, 403);
            }
            if (!$locked->isActive()) throw new ConflictHttpException('هذه المهمة مغلقة ولا يمكن استلامها.');
            if ($locked->status === 'escalated') throw new ConflictHttpException('هذه المهمة مصعّدة وتحتاج معالجة المدير قبل استئنافها.');
            if ($locked->assigned_to_user_id && (int)$locked->assigned_to_user_id!==(int)$actor->id) {
                throw new ConflictHttpException('تم استلام هذه المهمة بواسطة موظف آخر.');
            }
            if ($locked->claimed_at && (int)$locked->assigned_to_user_id === (int)$actor->id) {
                return $locked->load(['team','governorate']);
            }
            $this->assertClaimCapacity($actor,$locked,$actingAsAgent);
            $this->claimSource($actor,$locked);
            $from=$locked->status;
            $waitingForCorrection = $locked->source_type === 'listing_review' && $from === 'waiting_user';
            $next = $waitingForCorrection ? 'waiting_user' : 'in_progress';
            $metadata=$locked->metadata??[];
            if ($actingAsAgent && $this->isManager($actor)) $metadata['manager_agent_mode']=true;
            $metadata['assignment_source'] ??= 'received';
            $locked->forceFill([
                'assigned_to_user_id'=>$actor->id,
                'assigned_to_name_snapshot'=>$actor->name,
                'claimed_at'=>$locked->claimed_at?:now(),
                'status'=>$next,'waiting_since'=>$waitingForCorrection ? $locked->waiting_since : null,
                'last_activity_at'=>now(),'metadata'=>$metadata,
            ])->save();
            $this->event($locked,$actor,'claimed',$from,$next,['acting_as_agent'=>$actingAsAgent]);
            $this->audit->record($actor,'support_task.claimed',$locked,[
                'source_type'=>$locked->source_type,'source_id'=>$locked->source_id,'acting_as_agent'=>$actingAsAgent,
            ],$request,$locked->requester_user_id);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function assign(User $actor, SupportTask $task, User $assignee, Request $request): SupportTask
    {
        $this->assertManager($actor);
        $this->assertTaskInActorScope($actor,$task);
        $this->assertGenericTaskManagement($task);
        if (!$assignee->hasRole('support_agent')) {
            if (!($actor->is_platform_owner || $actor->hasRole('super_admin')) || !$assignee->hasRole('support_manager')) {
                throw ValidationException::withMessages(['user_id'=>['الإسناد الإداري يكون لموظف دعم. مدير الدعم يعمل على الطلبات عبر وضع «العمل كموظف دعم».']]);
            }
        }
        if ($task->source_type==='payment_review' && !$assignee->hasPermission('payments.review')) {
            throw ValidationException::withMessages(['user_id'=>['المهمة المالية تُسند لموظف دعم لديه صلاحية مراجعة المدفوعات.']]);
        }
        if ($assignee->hasRole('support_agent')) {
            $requiredPermission = $task->source_type === 'listing_review' ? 'listings.moderate' : 'support.handle_reports';
            if (!$assignee->hasPermission($requiredPermission)) {
                throw ValidationException::withMessages(['user_id'=>['الموظف غير مخوّل بمعالجة هذا النوع من المهام.']]);
            }
        }
        $this->assertAssigneeCanReceive($actor,$task,$assignee);
        return DB::transaction(function()use($actor,$task,$assignee,$request):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskInActorScope($actor,$locked);
            $this->assertAssigneeCanReceive($actor,$locked,$assignee);
            if (!$locked->isActive()) throw new ConflictHttpException('المهمة مغلقة.');
            if ($locked->status === 'escalated' && isset($locked->metadata['executive_escalation'])) {
                throw new ConflictHttpException('الحالة بانتظار قرار المدير العام.');
            }
            $before=$locked->assigned_to_user_id;
            $this->assignSource($locked,$assignee);
            $from=$locked->status;
            $next=in_array($locked->status,['new','needs_followup'],true)?'in_progress':$locked->status;
            $metadata=$locked->metadata??[];
            if ((int)$before !== (int)$assignee->id) unset($metadata['manager_agent_mode']);
            $metadata['assignment_source']='assigned';
            $locked->forceFill([
                'assigned_to_user_id'=>$assignee->id,'assigned_to_name_snapshot'=>$assignee->name,
                'claimed_at'=>(int)$before===(int)$assignee->id?$locked->claimed_at:null,'status'=>$next,
                'last_activity_at'=>now(),'metadata'=>$metadata,
            ])->save();
            $this->event($locked,$actor,'assigned',$from,$next,['from_user_id'=>$before,'to_user_id'=>$assignee->id]);
            $this->audit->record($actor,'support_task.assigned',$locked,['from_user_id'=>$before,'to_user_id'=>$assignee->id],$request,$locked->requester_user_id);
            $this->notifications->create($assignee->id,'support_task_assigned','قام مدير الدعم بإسناد مهمة لك','تمت إضافة «'.$locked->subject.'» إلى قائمة مهامك.','support_task',$locked->id,['task_id'=>$locked->id,'source_type'=>$locked->source_type,'destination'=>'my_tasks']);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function classify(
        User $actor, SupportTask $task, ?string $priority, ?string $severity, Request $request,
        ?string $category = null, bool $actingAsAgent = false,
    ): SupportTask
    {
        $managing = $this->isManager($actor) && !$actingAsAgent;
        if (!$managing) {
            abort_if($priority !== null || $request->has('severity'), 403);
            $this->assertTaskExecution($actor, $task, $actingAsAgent);
        }

        return DB::transaction(function()use($actor,$task,$priority,$severity,$request,$category,$actingAsAgent,$managing):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            if ($managing) {
                $this->assertTaskInActorScope($actor, $locked);
            } else {
                $this->assertTaskExecution($actor, $locked, $actingAsAgent);
            }
            $this->assertGenericTaskManagement($locked);
            $metadata=$locked->metadata??[];
            if ($category !== null) {
                if (!$locked->isActive() || !in_array($locked->source_type, ['support_ticket', 'report'], true)) {
                    throw ValidationException::withMessages(['category' => ['التصنيف متاح لمحادثات الدعم والبلاغات المفتوحة.']]);
                }
                $metadata['work_category']=$category;
            }
            if ($priority !== null) $metadata['manual_classification']=true;
            $locked->forceFill([
                'priority'=>$priority ?? $locked->priority,
                'severity'=>$priority !== null || $request->has('severity') ? $severity : $locked->severity,
                'metadata'=>$metadata,'last_activity_at'=>now(),
            ])->save();
            $this->event($locked,$actor,'classification_changed',$locked->status,$locked->status,[
                'priority'=>$locked->priority,'severity'=>$locked->severity,'category'=>$category,
            ]);
            $this->audit->record($actor,'support_task.classification_changed',$locked,[
                'priority'=>$locked->priority,'severity'=>$locked->severity,'category'=>$category,
            ],$request,$locked->requester_user_id);
            return $locked->fresh();
        });
    }

    public function setOperationalStatus(User $actor, SupportTask $task, string $status, Request $request, bool $actingAsAgent=false): SupportTask
    {
        $this->assertTaskExecution($actor,$task,$actingAsAgent);
        if (!in_array($task->source_type,['support_ticket','report'],true)) {
            throw ValidationException::withMessages(['task'=>['الحالة التشغيلية متاحة لمحادثات الدعم والبلاغات فقط.']]);
        }
        if (!in_array($status,['in_progress','waiting_internal'],true)) {
            throw ValidationException::withMessages(['status'=>['حالة تشغيلية غير مدعومة.']]);
        }
        return DB::transaction(function()use($actor,$task,$status,$request,$actingAsAgent):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskExecution($actor,$locked,$actingAsAgent);
            if (!$locked->isActive()) throw new ConflictHttpException('المهمة مغلقة.');
            $from=$locked->status;
            $locked->forceFill(['status'=>$status,'waiting_since'=>$status==='waiting_internal'?now():null,'last_activity_at'=>now()])->save();
            $this->event($locked,$actor,'operational_status_changed',$from,$status,['acting_as_agent'=>$actingAsAgent]);
            $this->audit->record($actor,'support_task.operational_status_changed',$locked,['from'=>$from,'to'=>$status,'acting_as_agent'=>$actingAsAgent],$request,$locked->requester_user_id);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function escalate(User $actor, SupportTask $task, string $reason, Request $request, bool $actingAsAgent=false): SupportTask
    {
        $this->assertTaskExecution($actor,$task,$actingAsAgent);
        $this->assertGenericTaskManagement($task);
        return DB::transaction(function()use($actor,$task,$reason,$request,$actingAsAgent):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskExecution($actor,$locked,$actingAsAgent);
            if (!$locked->isActive()) throw new ConflictHttpException('المهمة مغلقة.');
            if ($locked->status === 'escalated') throw new ConflictHttpException('المهمة مصعّدة بالفعل.');
            $from=$locked->status;
            $locked->forceFill([
                'status'=>'escalated','priority'=>'urgent','escalated_by_user_id'=>$actor->id,
                'escalated_at'=>now(),'escalation_reason'=>$reason,'last_activity_at'=>now(),
            ])->save();
            if (in_array($locked->source_type,['support_ticket','report'],true)) {
                $case=SupportCase::query()->lockForUpdate()->find($locked->source_id);
                if ($case) $case->forceFill(['escalated_at'=>now(),'escalation_level'=>max(1,(int)$case->escalation_level+1),'priority'=>'urgent','last_activity_at'=>now()])->save();
            }
            $this->event($locked,$actor,'escalated',$from,'escalated',['reason'=>$reason,'acting_as_agent'=>$actingAsAgent]);
            $this->audit->record($actor,'support_task.escalated',$locked,['reason'=>$reason,'acting_as_agent'=>$actingAsAgent],$request,$locked->requester_user_id);
            $this->notifyTaskManagers($locked,'مهمة دعم مصعّدة',$reason);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function reopen(User $actor, SupportTask $task, Request $request): SupportTask
    {
        $this->assertManager($actor);
        $this->assertTaskInActorScope($actor,$task);
        if (!in_array($task->source_type,['support_ticket','report'],true)) {
            throw ValidationException::withMessages(['task'=>['إعادة الفتح متاحة لمحادثات الدعم والبلاغات فقط.']]);
        }
        return DB::transaction(function()use($actor,$task,$request):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $case=SupportCase::query()->lockForUpdate()->findOrFail($locked->source_id);
            $from=$locked->status;
            $case->forceFill([
                'status'=>'in_progress','resolved_at'=>null,
                'last_activity_at'=>now(),'sla_due_at'=>now()->addHours(48),
            ])->save();
            $locked->forceFill([
                'status'=>'in_progress','sla_due_at'=>$case->sla_due_at,'last_activity_at'=>now(),
            ])->save();
            SupportCaseEvent::query()->create([
                'support_case_id'=>$case->id,'actor_user_id'=>$actor->id,
                'actor_name_snapshot'=>$actor->name,'event'=>'reopened_by_support_manager',
                'from_status'=>$from,'to_status'=>'in_progress','metadata'=>null,'created_at'=>now(),
            ]);
            $this->event($locked,$actor,'reopened',$from,'in_progress');
            $this->audit->record($actor,'support_task.reopened',$locked,[],$request,$locked->requester_user_id);
            return $locked->fresh();
        });
    }

    public function requestVerificationDocuments(User $actor, SupportTask $task, string $note, Request $request, bool $actingAsAgent=false): SupportTask
    {
        $this->assertTaskExecution($actor,$task,$actingAsAgent);
        if ($task->source_type!=='account_verification') throw ValidationException::withMessages(['task'=>['هذه العملية خاصة بطلبات تحقق الحسابات.']]);
        return DB::transaction(function()use($actor,$task,$note,$request,$actingAsAgent):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskExecution($actor,$locked,$actingAsAgent);
            if (Schema::hasTable('account_verification_profiles')) {
                DB::table('account_verification_profiles')->where('user_id',$locked->source_id)->whereIn('status',['pending','needs_more_info'])->update(['status'=>'needs_more_info','updated_at'=>now()]);
            }
            $metadata=$locked->metadata??[];$metadata['requested_documents_note']=$note;$metadata['requested_documents_at']=now()->toIso8601String();
            $from=$locked->status;
            $locked->forceFill(['status'=>'waiting_user','waiting_since'=>now(),'sla_due_at'=>null,'metadata'=>$metadata,'last_activity_at'=>now()])->save();
            $this->event($locked,$actor,'documents_requested',$from,'waiting_user',['note'=>$note,'acting_as_agent'=>$actingAsAgent]);
            $this->audit->record($actor,'account_verification.documents_requested',$locked,['note'=>$note,'acting_as_agent'=>$actingAsAgent],$request,$locked->requester_user_id);
            if ($locked->requester_user_id) $this->notifications->create((int)$locked->requester_user_id,'account_verification_documents_requested','مطلوب مستند إضافي',$note,'account_verification',$locked->source_id,['task_id'=>$locked->id]);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function rejectVerification(User $actor, SupportTask $task, string $reason, Request $request, bool $actingAsAgent=false): SupportTask
    {
        $this->assertTaskExecution($actor,$task,$actingAsAgent);
        if ($task->source_type!=='account_verification') throw ValidationException::withMessages(['task'=>['هذه العملية خاصة بطلبات تحقق الحسابات.']]);
        return DB::transaction(function()use($actor,$task,$reason,$request,$actingAsAgent):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskExecution($actor,$locked,$actingAsAgent);
            if (Schema::hasTable('account_verification_profiles')) DB::table('account_verification_profiles')->where('user_id',$locked->source_id)->update(['status'=>'rejected','updated_at'=>now()]);
            $metadata=$locked->metadata??[];$metadata['rejection_reason']=$reason;$from=$locked->status;
            $locked->forceFill(['status'=>'rejected','metadata'=>$metadata,'completed_at'=>now(),'last_activity_at'=>now()])->save();
            $this->event($locked,$actor,'verification_rejected',$from,'rejected',['reason'=>$reason,'acting_as_agent'=>$actingAsAgent]);
            $this->audit->record($actor,'account_verification.rejected',$locked,['reason'=>$reason,'acting_as_agent'=>$actingAsAgent],$request,$locked->requester_user_id);
            if ($locked->requester_user_id) $this->notifications->create((int)$locked->requester_user_id,'account_verification_rejected','تم رفض طلب التحقق',$reason,'account_verification',$locked->source_id,['task_id'=>$locked->id]);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function assertTaskOwnership(User $actor, SupportTask $task): void
    {
        if ($this->isManager($actor)) {
            $actingAsAgent = (int)$task->assigned_to_user_id === (int)$actor->id
                && !empty($task->metadata['manager_agent_mode']);
            $this->assertTaskInActorScope($actor,$task,$actingAsAgent);
            return;
        }
        $this->assertAgent($actor);
        $this->assertTaskInActorScope($actor,$task);
        if ((int)($task->assigned_to_user_id??0)!==(int)$actor->id || $task->isAwaitingAssignedReception()) throw new ConflictHttpException('يجب استلام المهمة أولاً قبل تنفيذ هذا الإجراء.');
    }

    public function assertCaseAccess(User $actor, SupportCase $case, bool $allowIntervention = true): SupportTask
    {
        $task = $this->caseTaskInTeam($actor, $case);
        if ($actor->is_platform_owner || $actor->hasRole('super_admin')) return $task;
        $this->assertTaskOwnership($actor, $task);
        $owns = (int) $task->assigned_to_user_id === (int) $actor->id && !$task->isAwaitingAssignedReception();
        if (!$owns && !($allowIntervention && $this->isManager($actor) && $task->status === 'escalated')) {
            throw new ConflictHttpException('يجب استلام المهمة أولاً.');
        }

        return $task;
    }

    public function scopedCaseTasks(User $actor): Builder
    {
        return $this->visibleTaskQuery($actor)->whereIn('source_type', ['report', 'support_ticket']);
    }

    public function caseTaskInTeam(User $actor, SupportCase $case): SupportTask
    {
        abort_if($case->channel === 'assistant', 404);
        $type = $case->kind === 'report' ? 'report' : 'support_ticket';
        $task = $case->review_task_id ? SupportTask::query()->where('source_type','listing_review')->find($case->review_task_id)
            : (SupportTask::query()->where('source_type', $type)->where('source_id', $case->id)->first() ?? $this->projectSupportCase($case));
        abort_if(!$task, 404);
        $actingAsAgent = (int) $task->assigned_to_user_id === (int) $actor->id
            && !empty($task->metadata['manager_agent_mode']);
        $this->assertTaskInActorScope($actor, $task, $actingAsAgent);

        return $task;
    }

    public function canAccessFallbackScope(User $actor): bool
    {
        if ($actor->is_platform_owner || $actor->hasRole('super_admin')) return true;
        $fallbackId = app(SupportTeamRoutingService::class)->fallbackTeamId();
        return $fallbackId !== null && in_array($fallbackId, $this->actorTeamIds($actor), true);
    }

    public function assertTaskExecution(User $actor, SupportTask $task, bool $actingAsAgent=false): void
    {
        $this->assertTaskInActorScope($actor,$task,$actingAsAgent);
        if ($this->isManager($actor)) {
            if (!$actingAsAgent || (int)($task->assigned_to_user_id??0)!==(int)$actor->id || $task->isAwaitingAssignedReception()) {
                throw new ConflictHttpException('فعّل وضع «العمل كموظف دعم» واستلم المهمة قبل تنفيذ الإجراء.');
            }
            $this->assertCanHandleType($actor,$task->source_type,$actingAsAgent);
            return;
        }
        $this->assertCanHandleType($actor,$task->source_type,$actingAsAgent);
        if ((int)($task->assigned_to_user_id??0)!==(int)$actor->id || $task->isAwaitingAssignedReception()) throw new ConflictHttpException('يجب استلام المهمة أولاً قبل تنفيذ هذا الإجراء.');
    }

    public function teamMetrics(User $actor, ?string $period = null): array
    {
        $this->assertManager($actor);
        $this->ensureSupportStaffMemberships();
        $teamIds=$this->managedTeamIds($actor);
        if ($teamIds===[]) return [];
        $members=DB::table('support_team_members as m')
            ->join('users as u','u.id','=','m.user_id')
            ->join('support_teams as t','t.id','=','m.support_team_id')
            ->whereIn('m.support_team_id',$teamIds)->where('t.is_active',true)
            ->select('m.user_id','u.name','m.member_role','m.is_available','m.capacity','m.support_team_id','t.name_ar as team_name')
            ->orderBy('u.name')->get();
        $ids=$members->pluck('user_id')->map(fn($id)=>(int)$id)->unique()->values();
        $tasks=SupportTask::query()->whereIn('support_team_id',$teamIds)->whereNotIn('source_type', ['contact_followup','archived_correction'])->whereIn('assigned_to_user_id',$ids)
            ->get(['support_team_id','assigned_to_user_id','source_type','status','priority','sla_due_at','claimed_at','completed_at','created_at','last_activity_at'])
            ->groupBy(fn ($task) => "$task->support_team_id:$task->assigned_to_user_id");
        $responses=SupportCase::query()->whereIn('assigned_to_user_id',$ids)
            ->whereIn('id', SupportTask::query()->select('source_id')->whereIn('support_team_id', $teamIds)
                ->whereIn('source_type', ['support_ticket', 'report']))->whereNotNull('first_response_at')
            ->latest('id')->limit(1000)->get(['assigned_to_user_id','created_at','first_response_at'])->groupBy('assigned_to_user_id');
        $dayEnd = now('Asia/Aden')->startOfDay()->addDay();
        $periodStart = $dayEnd->copy()->subDays(match ($period) { '7d' => 7, '30d' => 30, default => 1 })->utc();
        $periodEnd = $dayEnd->utc();
        $activity = DB::table('support_task_events as event')
            ->join('support_tasks as task', 'task.id', '=', 'event.support_task_id')
            ->whereIn('task.support_team_id', $teamIds)->whereIn('event.actor_user_id', $ids)
            ->where('task.source_type', '!=', 'contact_followup')
            ->select('task.support_team_id', 'event.actor_user_id')
            ->selectRaw('MAX(event.created_at) AS last_activity_at')
            ->selectRaw('COUNT(DISTINCT CASE WHEN event.created_at >= ? AND event.created_at < ? THEN event.support_task_id END) AS active_in_period',
                [$periodStart, $periodEnd])
            ->groupBy('task.support_team_id', 'event.actor_user_id')->get()
            ->keyBy(fn ($row) => "$row->support_team_id:$row->actor_user_id");
        return $members->map(function($member)use($tasks,$responses,$periodStart,$periodEnd,$activity):array{
            $key = "$member->support_team_id:$member->user_id";
            $rows=$tasks->get($key,collect());
            $recordedActivity = $activity->get($key);
            $active=$rows->whereIn('status',self::ACTIVE_STATUSES);
            $claims=$rows->filter(fn($t)=>$t->claimed_at!==null);
            $completed=$rows->filter(fn($t)=>$t->completed_at!==null);
            $responseRows=$responses->get($member->user_id,collect());
            $avgClaim=$claims->isEmpty()?null:(int)round($claims->avg(fn($t)=>Carbon::parse($t->created_at)->diffInMinutes(Carbon::parse($t->claimed_at))));
            $avgCompletion=$completed->isEmpty()?null:(int)round($completed->avg(fn($t)=>Carbon::parse($t->claimed_at?:$t->created_at)->diffInMinutes(Carbon::parse($t->completed_at))));
            $avgResponse=$responseRows->isEmpty()?null:(int)round($responseRows->avg(fn($c)=>Carbon::parse($c->created_at)->diffInMinutes(Carbon::parse($c->first_response_at))));
            $capacity=max(1,(int)$member->capacity);
            return [
                'id'=>(int)$member->user_id,'name'=>$member->name,'role'=>$member->member_role==='manager'?'support_manager':'support_agent',
                'team_id'=>(int)$member->support_team_id,'team_name'=>$member->team_name,'is_available'=>(bool)$member->is_available,'capacity'=>$capacity,
                'open_tasks'=>$active->count(),'closed_tasks'=>$rows->whereIn('status',['completed','rejected'])->count(),
                'completed_today'=>$rows->filter(fn($t)=>$t->completed_at&&Carbon::parse($t->completed_at)->isToday())->count(),
                'completed_in_period'=>$completed->filter(fn ($task) => in_array($task->status, self::CLOSED_STATUSES, true)
                    && $task->completed_at->gte($periodStart) && $task->completed_at->lt($periodEnd))->count(),
                'active_in_period'=>(int) ($recordedActivity?->active_in_period ?? 0),
                'overdue_tasks'=>$active->filter(fn($t)=>$t->sla_due_at&&Carbon::parse($t->sla_due_at)->lte(now()))->count(),
                'urgent_tasks'=>$active->where('priority','urgent')->count(),'workload_percent'=>(int)round(min(100,$active->count()/$capacity*100)),
                'average_claim_minutes'=>$avgClaim,'average_response_minutes'=>$avgResponse,'average_completion_minutes'=>$avgCompletion,
                'tickets'=>$rows->where('source_type','support_ticket')->count(),'verifications'=>$rows->where('source_type','account_verification')->count(),
                'listing_reviews'=>$rows->where('source_type','listing_review')->count(),'reports'=>$rows->where('source_type','report')->count(),
                'last_activity_at'=>$recordedActivity?->last_activity_at,
            ];
        })->values()->all();
    }

    public function dashboard(User $actor, bool $actingAsAgent = false, bool $workspaceV2 = false): array
    {
        $this->ensureWorkspaceSeeded();
        $this->ensureSupportStaffMembership($actor);
        if ($actingAsAgent && $this->isManager($actor)) {
            $dashboard = $this->agentDashboard($actor, true, $workspaceV2);
        } elseif ($actor->is_platform_owner || $actor->hasRole('super_admin')) {
            $dashboard = $this->platformDashboard();
        } elseif ($this->isManager($actor)) {
            $dashboard = $this->managerDashboard($actor);
        } else {
            $this->assertAgent($actor);
            $dashboard = $this->agentDashboard($actor, false, $workspaceV2);
        }

        if (!$workspaceV2) return $dashboard;

        $base = $this->visibleTaskQuery($actor, $actingAsAgent)->where('source_type', '!=', 'account_verification');
        $worker = $this->isSupportAgent($actor) || $actingAsAgent;
        foreach (self::WORKSPACE_BUCKETS as $scope) {
            $query = clone $base;
            $this->applyWorkspaceScope($query, $actor, $scope, $worker);
            $dashboard[$scope] = $query->count();
        }
        $dashboard['governorate_ids'] = $this->governorateIds($actor, $actingAsAgent);
        $dashboard['governorate_codes'] = DB::table('governorates')
            ->whereIn('id', $dashboard['governorate_ids'])->pluck('code')->all();

        return $dashboard;
    }

    public function taskData(SupportTask $task, User $actor): array
    {
        $task->loadMissing(['team:id,name_ar,is_fallback','governorate:id,name_ar']);
        $remaining=$task->isActive() && $task->sla_due_at ? now()->diffInMinutes($task->sla_due_at,false) : null;
        $mine = (int)($task->assigned_to_user_id ?? 0) === (int)$actor->id;
        $pickupDue = !$task->claimed_at && in_array($task->status, [...self::INBOX_STATUSES, 'in_progress'], true)
            ? $task->created_at?->copy()->addHour() : null;
        $canReceiveCorrection = $mine && $task->source_type === 'listing_review' &&
            $task->status === 'waiting_user' && $task->isAwaitingAssignedReception();
        $assignmentSource = null;
        if ($task->assigned_to_user_id) {
            $assignmentSource = $task->metadata['assignment_source'] ?? null;
            if ($assignmentSource === null) {
                $legacyEvent = array_key_exists('legacy_assignment_event', $task->getAttributes())
                    ? $task->legacy_assignment_event
                    : SupportTaskEvent::query()->where('support_task_id', $task->id)
                        ->whereIn('event', ['assigned', 'released_to_inbox'])->latest('id')->value('event');
                $assignmentSource = $legacyEvent === 'assigned' ? 'assigned' : ($task->claimed_at ? 'received' : null);
            }
        }
        return [
            'id'=>$task->id,'source_type'=>$task->source_type,'source_id'=>$task->source_id,'source_reference'=>$task->source_reference,'subject'=>$task->subject,
            'category'=>$task->metadata['work_category'] ?? $task->source_type, 'assignment_source'=>$assignmentSource,
            'requester_user_id'=>$task->requester_user_id,'requester_name'=>$task->requester_name_snapshot,'status'=>$task->status,'priority'=>$task->priority,'severity'=>$task->severity,
            'support_team_id'=>$task->support_team_id,'support_team_name'=>$task->team?->name_ar,'governorate_id'=>$task->governorate_id,'governorate_name'=>$task->governorate?->name_ar,
            'assigned_to_user_id'=>$task->assigned_to_user_id,'assigned_to_name'=>$task->assigned_to_name_snapshot,
            'created_at'=>$task->created_at?->toIso8601String(),'claimed_at'=>$task->claimed_at?->toIso8601String(),'completed_at'=>$task->completed_at?->toIso8601String(),
            'last_activity_at'=>$task->last_activity_at?->toIso8601String(),'sla_due_at'=>$task->sla_due_at?->toIso8601String(),
            'unread_replies' => (int)$task->unread_replies,
            'last_message_preview' => $task->last_message_preview === null ? null : mb_substr($task->last_message_preview, 0, 150),
            'last_message_at' => $task->last_message_at ? Carbon::parse($task->last_message_at)->toIso8601String() : null,
            'last_message_mine' => (int) $task->last_message_actor_id === (int) $actor->id,
            'customer_case_id' => $task->customer_case_id ? (int) $task->customer_case_id : null,
            'remaining_minutes'=>$remaining,'is_overdue'=>$remaining!==null&&$remaining<0,'is_mine'=>$mine,
            'pickup_due_at'=>$pickupDue?->toIso8601String(), 'is_unreceived_overdue'=>$pickupDue?->lte(now()) ?? false,
            'can_claim'=>$canReceiveCorrection || ($pickupDue !== null && (!$task->assigned_to_user_id || $mine)),
            'escalated_at'=>$task->escalated_at?->toIso8601String(),'escalation_reason'=>$task->escalation_reason,
            'metadata'=>($task->metadata??[]) + ['routing_reason'=>!$task->governorate_id ? 'unknown_governorate' : ($task->team?->is_fallback ? 'no_eligible_member' : 'governorate_team')],
        ];
    }

    private function agentDashboard(User $actor, bool $actingAsAgent, bool $workspaceV2): array
    {
        $base=$this->visibleTaskQuery($actor, $actingAsAgent);
        if ($workspaceV2) $base->where('source_type', '!=', 'account_verification');
        return [
            'mode'=>'agent','inbox_new'=>(clone $base)->whereNull('assigned_to_user_id')->whereIn('status',self::INBOX_STATUSES)->count(),
            'my_tasks'=>(clone $base)->where('assigned_to_user_id',$actor->id)->whereIn('status',self::ACTIVE_STATUSES)->count(),
            'account_verifications'=>(clone $base)->where('source_type','account_verification')->whereIn('status',self::ACTIVE_STATUSES)->count(),
            'listing_reviews'=>(clone $base)->where('source_type','listing_review')->whereIn('status',self::ACTIVE_STATUSES)->count(),
            'tickets'=>(clone $base)->where('source_type','support_ticket')->whereIn('status',self::ACTIVE_STATUSES)->count(),
            'reports'=>(clone $base)->where('source_type','report')->whereIn('status',self::ACTIVE_STATUSES)->count(),
            'waiting_user'=>(clone $base)->where('assigned_to_user_id',$actor->id)->where('status','waiting_user')->count(),
            'overdue'=>(clone $base)->where('assigned_to_user_id',$actor->id)->whereIn('status',self::ACTIVE_STATUSES)->whereNotNull('sla_due_at')->where('sla_due_at','<=',now())->count(),
            'attention'=>$this->attentionQuery($base,$actor->id)->limit(8)->get()->map(fn(SupportTask $t)=>$this->taskData($t,$actor))->values(),
        ];
    }

    private function managerDashboard(User $actor): array
    {
        $scoped = SupportTask::query()->whereNotIn('source_type', ['contact_followup', 'account_verification']);
        $this->applyActorTeamScope($scoped, $actor);
        $active = (clone $scoped)->whereIn('status', self::ACTIVE_STATUSES);
        $processing = clone $active;
        $intervention = clone $active;
        $unreceivedOverdue = clone $active;
        $this->filterProcessing($processing);
        $this->filterIntervention($intervention);
        $this->filterUnreceivedOverdue($unreceivedOverdue);
        $claimed = (clone $scoped)->whereNotNull('claimed_at');
        $claimed=$claimed->latest('id')->limit(300)->get(['claimed_at','created_at']);
        $avg=$claimed->isEmpty()?null:(int)round($claimed->avg(fn(SupportTask $t)=>$t->created_at->diffInMinutes($t->claimed_at)));
        $team=collect($this->teamMetrics($actor));
        return [
            'mode'=>'manager','unassigned'=>(clone $active)->whereNull('assigned_to_user_id')->whereIn('status',self::INBOX_STATUSES)->count(),
            'in_progress'=>$processing->count(),
            'intervention'=>$intervention->count(),
            'unreceived_overdue'=>$unreceivedOverdue->count(),
            'overdue'=>(clone $active)->whereNotNull('sla_due_at')->where('sla_due_at','<=',now())->count(),
            'waiting_user'=>(clone $active)->where('status','waiting_user')->count(),'escalated'=>(clone $active)->where('status','escalated')->count(),
            'critical_reports'=>(clone $active)->where('source_type','report')->where('severity','critical')->count(),
            'active_agents'=>$team->where('role','support_agent')->count(),'available_agents'=>$team->where('role','support_agent')->where('is_available',true)->count(),
            'team_open'=>$team->sum('open_tasks'),'completed_today'=>$team->sum('completed_today'),
            'average_claim_minutes'=>$avg,'average_response_minutes'=>$team->whereNotNull('average_response_minutes')->avg('average_response_minutes')===null?null:(int)round($team->whereNotNull('average_response_minutes')->avg('average_response_minutes')),
        ];
    }

    private function platformDashboard(): array
    {
        $active=SupportTask::query()->whereNotIn('source_type', ['contact_followup','archived_correction'])->whereIn('status',self::ACTIVE_STATUSES);
        $claimed=SupportTask::query()->whereNotNull('claimed_at')->latest('id')->limit(300)->get(['claimed_at','created_at']);
        $avg=$claimed->isEmpty()?null:(int)round($claimed->avg(fn(SupportTask $t)=>$t->created_at->diffInMinutes($t->claimed_at)));
        $today=now()->startOfDay();
        return [
            'mode'=>'platform','users'=>User::query()->count(),
            'pending_listing_reviews'=>Property::query()->whereIn('review_status',['submitted','under_review'])->count(),
            'pending_verifications'=>Schema::hasTable('account_verification_profiles')
                ?DB::table('account_verification_profiles')->whereIn('status',['pending','needs_more_info'])->count():0,
            'open_support_tasks'=>(clone $active)->count(),
            'critical_reports'=>(clone $active)->where('source_type','report')->where('severity','critical')->count(),
            'overdue'=>(clone $active)->whereNotNull('sla_due_at')->where('sla_due_at','<=',now())->count(),
            'escalated'=>(clone $active)->where('status','escalated')->count(),
            'support_agents'=>User::query()->whereHas('roles',fn($q)=>$q->where('roles.key','support_agent'))
                ->where('account_status',User::STATUS_ACTIVE)->count(),
            'support_managers'=>User::query()->whereHas('roles',fn($q)=>$q->where('roles.key','support_manager'))
                ->where('account_status',User::STATUS_ACTIVE)->count(),
            'average_claim_minutes'=>$avg,
            'average_response_minutes'=>$this->averageSupportResponseMinutes(),
            'bookings'=>Schema::hasTable('viewing_bookings')?DB::table('viewing_bookings')->count():0,
            'regions'=>Schema::hasTable('governorates')?DB::table('governorates')->count():0,
            'service_orders'=>Schema::hasTable('service_orders')?DB::table('service_orders')->count():0,
            'today'=>[
                'new_users'=>User::query()->where('created_at','>=',$today)->count(),
                'listing_reviews'=>Property::query()->whereNotNull('submitted_at')->where('submitted_at','>=',$today)->count(),
                'verification_requests'=>Schema::hasTable('account_verification_profiles')
                    ?DB::table('account_verification_profiles')->where('created_at','>=',$today)->count():0,
                'new_support_tasks'=>SupportTask::query()->where('created_at','>=',$today)->count(),
                'critical_reports'=>SupportTask::query()->where('source_type','report')->where('severity','critical')
                    ->where('created_at','>=',$today)->count(),
            ],
        ];
    }

    private function syncAccountVerifications(): void
    {
        if (!Schema::hasTable('account_verification_profiles')) return;
        $rows=DB::table('account_verification_profiles')->orderByDesc('id')->limit(500)->get();
        if($rows->isEmpty())return;
        $userIds=$rows->pluck('user_id')->filter()->map(fn($id)=>(int)$id)->unique()->values();
        $users=User::query()->whereIn('id',$userIds)->get()->keyBy('id');
        $existingTasks=SupportTask::query()->where('source_type','account_verification')
            ->whereIn('source_id',$userIds)->get()->keyBy(fn(SupportTask $t)=>(int)$t->source_id);
        foreach($rows as $row){
            $user=$users->get((int)$row->user_id);if(!$user)continue;
            $existing=$existingTasks->get((int)$row->user_id);
            $sourceStatus=(string)($row->status??'pending');
            $updated=isset($row->updated_at)?Carbon::parse($row->updated_at):null;
            $followup=$existing?->status==='waiting_user' && $existing?->waiting_since && $updated && $updated->greaterThan($existing->waiting_since);
            $status=match(true){
                $sourceStatus==='approved'=>'completed',
                $sourceStatus==='rejected'=>'rejected',
                $followup=>'needs_followup',
                $sourceStatus==='needs_more_info'=>'waiting_user',
                default=>$existing?->assigned_to_user_id?'in_progress':'new',
            };
            $type=(string)($row->type??'account');
            $created=isset($row->created_at)?Carbon::parse($row->created_at):now();
            $sla=in_array($status,['waiting_user','completed','rejected'],true)
                ?null
                :($followup?now()->addHours(24):($existing?->sla_due_at?:$created->copy()->addHours(24)));
            $task=$this->upsertTask(
                'account_verification',(int)$row->user_id,'KYC-'.$row->user_id,
                'طلب تحقق '.match($type){'owner'=>'مالك','broker'=>'دلال','office'=>'مكتب عقارات',default=>'حساب'},
                $user,$status,'normal',null,$existing?->assigned_to_user_id,$existing?->assigned_to_name_snapshot,
                $sla,$updated,['verification_type'=>$type],false
            );
            $existingTasks->put((int)$row->user_id,$task);
        }
    }

    private function syncListings(): void
    {
        Property::query()->whereNotNull('review_status')->latest('id')->limit(500)->pluck('id')
            ->each(fn ($id) => $this->projectListing((int) $id));
    }

    private function syncSupportCases(): void
    {
        $cases=SupportCase::query()->whereNull('review_task_id')->where(fn ($q) => $q->whereNull('channel')->orWhere('channel','<>','assistant'))->latest('id')->limit(500)->get();
        if($cases->isEmpty())return;
        $caseIds=$cases->pluck('id')->map(fn($id)=>(int)$id)->values();
        $tasks=SupportTask::query()->whereIn('source_type',['support_ticket','report'])
            ->whereIn('source_id',$caseIds)->get();
        $existingByKey=$tasks->keyBy(fn(SupportTask $t)=>$t->source_type.':'.$t->source_id);
        $requesterIds=$cases->pluck('requester_user_id')->filter()->map(fn($id)=>(int)$id)->unique()->values();
        $requesters=User::query()->whereIn('id',$requesterIds)->get()->keyBy('id');
        foreach($cases as $case){
            $type=$case->kind==='report'?'report':'support_ticket';
            $existing=$existingByKey->get($type.':'.$case->id);
            $status=match($case->status){
                'resolved'=>'completed','dismissed'=>'rejected','waiting_requester'=>'waiting_user',
                'in_progress'=>$existing?->status==='waiting_user'?'needs_followup':
                    ($existing?->status==='waiting_internal'?'waiting_internal':'in_progress'),
                default=>$case->assigned_to_user_id?'in_progress':'new',
            };
            if($case->escalated_at&&!in_array($status,['completed','rejected','waiting_user'],true))$status='escalated';
            $priority=match($case->priority){'urgent','high'=>'urgent','low'=>'low',default=>'normal'};
            $severity=$case->kind==='report'?match($case->reason_code){
                'fraud','scam','impersonation','suspicious_documents','dangerous_content'=>'critical',
                'abuse','privacy'=>'high','spam','duplicate'=>'low',default=>'medium'
            }:null;
            if($severity==='critical')$priority='urgent';
            $task=$this->upsertTask(
                $type,$case->id,$case->reference,$case->subject,
                $case->requester_user_id?$requesters->get((int)$case->requester_user_id):null,
                $status,$priority,$severity,$case->assigned_to_user_id,$case->assigned_to_name_snapshot,
                $case->sla_due_at,$case->updated_at,[
                    'kind'=>$case->kind,'reason_code'=>$case->reason_code,
                    'target_type'=>$case->target_type,'target_id'=>$case->target_id,
                ],false
            );
            $existingByKey->put($type.':'.$case->id,$task);
            if($type==='report'&&$severity==='critical')$this->notifyCriticalReportManagers($task);
        }
    }

    private function upsertTask(
        string $sourceType,int $sourceId,?string $sourceReference,string $subject,?User $requester,
        string $status,string $priority,?string $severity,?int $assigneeId,?string $assigneeName,
        mixed $slaDueAt,mixed $sourceUpdatedAt,array $metadata,bool $releaseAssignment
    ): SupportTask {
        $task=SupportTask::query()->firstOrNew(['source_type'=>$sourceType,'source_id'=>$sourceId]);
        $isNew=!$task->exists;$oldStatus=$task->status;
        $current=$task->metadata??[];$manual=($current['manual_classification']??false)===true;
        if ($oldStatus === 'escalated' && isset($current['executive_escalation'])) {
            if (in_array($status, self::ACTIVE_STATUSES, true)) {
                $status = 'escalated';
                $priority = $task->priority;
                $releaseAssignment = false;
            } else {
                unset($current['executive_escalation']);
            }
        }
        $task->source_reference=$sourceReference;$task->subject=$subject;
        $task->requester_user_id=$requester?->id;$task->requester_name_snapshot=$requester?->name;
        $task->status=$status;
        if(!$manual){$task->priority=$priority;$task->severity=$severity;}
        if($releaseAssignment){
            $task->assigned_to_user_id=null;$task->assigned_to_name_snapshot=null;$task->claimed_at=null;
            unset($current['assignment_source'], $current['manager_agent_mode']);
        }elseif($assigneeId){
            $task->assigned_to_user_id=$assigneeId;$task->assigned_to_name_snapshot=$assigneeName;
            if (!$task->isAwaitingAssignedReception()) $task->claimed_at=$task->claimed_at?:now();
        }
        if($status==='waiting_user'&&$oldStatus!=='waiting_user')$task->waiting_since=now();
        elseif($status!=='waiting_user')$task->waiting_since=null;
        $task->sla_due_at=$slaDueAt;$task->source_updated_at=$sourceUpdatedAt;
        $task->last_activity_at=$sourceUpdatedAt?:now();$task->metadata=array_merge($current,$metadata);
        if (Schema::hasColumn('support_tasks','completed_at')) $task->completed_at=in_array($status,['completed','rejected'],true)?($task->completed_at?:now()):null;
        $task->save();
        if($isNew)$this->event($task,null,'created_from_source',null,$status);
        elseif($oldStatus&&$oldStatus!==$status)$this->event($task,null,'source_status_synced',$oldStatus,$status);
        if (Schema::hasColumn('support_tasks','support_team_id')) $task=$this->routeTask($task,$this->governorateIdFromMetadata($task->metadata??[]));
        return $task;
    }

    private function claimSource(User $actor, SupportTask $task): void
    {
        if($task->source_type==='payment_review'){
            $payment=PropertyPayment::query()->lockForUpdate()->findOrFail($task->source_id);
            if(!in_array($payment->status,['proof_submitted','under_review'],true))throw new ConflictHttpException('إثبات الدفع لم يعد بانتظار التحقق.');
            if($payment->status!=='under_review')$payment->forceFill(['status'=>'under_review'])->save();
            return;
        }
        if($task->source_type==='listing_review'){

            $property=Property::query()->lockForUpdate()->findOrFail($task->source_id);
            $assigned=(int)($property->review_assigned_to_user_id??0);
            if($assigned>0&&$assigned!==(int)$actor->id)throw new ConflictHttpException('تم استلام الإعلان بواسطة موظف آخر.');
            if ($property->review_status === 'returned_for_correction' && $task->status === 'waiting_user'
                && (int) $task->assigned_to_user_id === (int) $actor->id) {
                $property->forceFill([
                    'review_assigned_to_user_id' => $actor->id,
                    'review_assigned_at' => $property->review_assigned_at ?: now(),
                ])->save();
                return;
            }
            if(!in_array($property->review_status,['submitted','under_review'],true))throw new ConflictHttpException('الإعلان لم يعد في قائمة التحقيق.');
            $from=$property->review_status;
            $property->forceFill([
                'review_status'=>'under_review','status'=>'pending',
                'review_assigned_to_user_id'=>$actor->id,'review_assigned_at'=>$property->review_assigned_at?:now(),
            ])->save();
            if($from!=='under_review'){
                ListingReview::query()->create([
                    'listing_id'=>$property->id,'actor_user_id'=>$actor->id,'actor_name_snapshot'=>$actor->name,
                    'action'=>'review_started','from_review_status'=>$from,'to_review_status'=>'under_review',
                    'reason'=>null,'listing_snapshot'=>[
                        'id'=>$property->id,'title'=>$property->title,
                        'status'=>$property->status,'review_status'=>'under_review',
                    ],'metadata'=>['support_task_id'=>$task->id],'created_at'=>now(),
                ]);
            }
            return;
        }
        if(in_array($task->source_type,['support_ticket','report'],true)){
            $case=SupportCase::query()->lockForUpdate()->findOrFail($task->source_id);
            $assigned=(int)($case->assigned_to_user_id??0);
            if($assigned>0&&$assigned!==(int)$actor->id)throw new ConflictHttpException('تم استلام الحالة بواسطة موظف آخر.');
            $from=$case->status;
            $case->forceFill([
                'status'=>$case->status==='open'?'in_progress':$case->status,
                'assigned_to_user_id'=>$actor->id,'assigned_to_name_snapshot'=>$actor->name,
                'last_activity_at'=>now(),
            ])->save();
            SupportCaseEvent::query()->create([
                'support_case_id'=>$case->id,'actor_user_id'=>$actor->id,'actor_name_snapshot'=>$actor->name,
                'event'=>'claimed','from_status'=>$from,'to_status'=>$case->status,
                'metadata'=>['support_task_id'=>$task->id],'created_at'=>now(),
            ]);
        }
    }

    private function assignSource(SupportTask $task, User $assignee): void
    {
        if($task->source_type==='payment_review'){
            PropertyPayment::query()->whereKey($task->source_id)->whereIn('status',['proof_submitted','under_review'])->update(['status'=>'under_review','updated_at'=>now()]);
            return;
        }
        if ($task->source_type === 'listing_review') {
            $listing = Property::query()->lockForUpdate()->find($task->source_id);
            if (!$listing) return;
            $changes = ['review_assigned_to_user_id' => $assignee->id, 'review_assigned_at' => now(), 'updated_at' => now()];
            if ($listing->review_status !== 'returned_for_correction') {
                $changes += ['review_status' => 'under_review', 'status' => 'pending'];
            }
            Property::query()->whereKey($listing->id)->update($changes);
            return;
        }
        if(in_array($task->source_type,['support_ticket','report'],true)){
            $case=SupportCase::query()->find($task->source_id);
            SupportCase::query()->whereKey($task->source_id)->update([
                'status'=>$case?->status==='open'?'in_progress':($case?->status??'in_progress'),'assigned_to_user_id'=>$assignee->id,
                'assigned_to_name_snapshot'=>$assignee->name,'last_activity_at'=>now(),'updated_at'=>now(),
            ]);
        }
    }

    private function attentionQuery(Builder $base, int $userId): Builder
    {
        return (clone $base)->where(function(Builder $q)use($userId):void{
            $q->where(function(Builder $mine)use($userId):void{
                $mine->where('assigned_to_user_id',$userId)->where(function(Builder $a):void{
                    $a->where('status','needs_followup')->orWhere('priority','urgent')
                      ->orWhere(fn(Builder $o)=>$o->whereNotNull('sla_due_at')->where('sla_due_at','<=',now()->addHours(2)));
                });
            })->orWhere(fn(Builder $inbox)=>$inbox->whereNull('assigned_to_user_id')->where('priority','urgent'));
        })->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END")->orderBy('sla_due_at');
    }

    private function averageSupportResponseMinutes(?int $assigneeId=null): ?int
    {
        $query=SupportCase::query()->whereNotNull('first_response_at');
        if($assigneeId!==null)$query->where('assigned_to_user_id',$assigneeId);
        $rows=$query->latest('id')->limit(200)->get(['created_at','first_response_at']);
        if($rows->isEmpty())return null;
        return (int)round($rows->avg(fn(SupportCase $case)=>$case->created_at->diffInMinutes($case->first_response_at)));
    }

    private function notifyCriticalReportManagers(SupportTask $task): void
    {
        $metadata=$task->metadata??[];
        if(($metadata['critical_manager_notified']??false)===true)return;
        $managers=User::query()
            ->where('account_status',User::STATUS_ACTIVE)
            ->whereHas('roles',fn($q)=>$q->where('roles.key','support_manager'))
            ->get();
        foreach($managers as $manager){
            $this->notifications->create(
                $manager->id,'critical_support_report','بلاغ حرج يحتاج متابعة',
                $task->subject,'support_task',$task->id,
                ['task_id'=>$task->id,'source_id'=>$task->source_id,'severity'=>'critical']
            );
        }
        $metadata['critical_manager_notified']=true;
        $task->forceFill(['metadata'=>$metadata])->save();
    }

    private function applyAgentTypePermissions(Builder $query, User $actor): void
    {
        $routing = app(SupportTeamRoutingService::class);
        $query->where(function (Builder $visible) use ($actor, $routing): void {
            foreach ([['listing_review'], ['payment_review', self::RECEIVABLE_FOLLOWUP], ['report','support_ticket','account_verification']] as $types) {
                $eligible = $routing->eligibleAgents($types[0])->where('member.user_id',$actor->id)->select('team.id');
                $visible->orWhere(fn (Builder $group) => $group->whereIn('source_type',$types)->whereIn('support_team_id',$eligible));
            }
        });
    }

    private function assertCanHandleType(User $actor, string $type, bool $actingAsAgent=false): void
    {
        if ($type === self::RECEIVABLE_FOLLOWUP) {
            abort_unless($actor->hasRole('support_agent') && $actor->hasPermission('payments.review'), 403);
        }
        if($this->isManager($actor)){
            if(!$actingAsAgent) throw new ConflictHttpException('فعّل وضع «العمل كموظف دعم» قبل استلام مهمة بنفسك.');
            if (!$actor->hasRole('support_agent')) return;
        }
        $this->assertAgent($actor);
        if($type==='listing_review'&&!$actor->hasPermission('listings.moderate'))abort(403);
        if($type==='payment_review'&&!$actor->hasPermission('payments.review'))abort(403);
        if(in_array($type,['support_ticket','report','account_verification'],true)&&!$actor->hasPermission('support.handle_reports'))abort(403);
    }

    private function assertAgent(User $actor): void
    {
        if(!$actor->hasRole('support_agent'))abort(403);
    }

    private function assertManager(User $actor): void
    {
        if(!$this->isManager($actor))abort(403);
    }

    private function isManager(User $actor): bool
    {
        return $actor->is_platform_owner||$actor->hasRole('super_admin')
            ||$actor->hasRole('support_manager')||$actor->hasPermission('support.manage');
    }

    private function isSupportAgent(User $actor): bool
    {
        return $actor->hasRole('support_agent')&&!$this->isManager($actor);
    }

    public function projectPayment(PropertyPayment|int $payment): SupportTask
    {
        return app(FinancialSupportTaskService::class)->projectPayment($payment);
    }

    public function projectSource(string $type, int $sourceId): ?SupportTask
    {
        return match($type) {
            'account_verification' => $this->projectAccountVerification($sourceId),
            'listing_review' => $this->projectListing($sourceId),
            'support_ticket', 'report' => $this->projectSupportCase($sourceId),
            'payment_review' => $this->projectPayment($sourceId),
            default => null,
        };
    }

    public function projectAccountVerification(int $userId): ?SupportTask
    {
        if (!Schema::hasTable('account_verification_profiles')) return null;
        $row=DB::table('account_verification_profiles')->where('user_id',$userId)->first();
        $user=User::query()->find($userId);
        if(!$row||!$user)return null;
        $existing=SupportTask::query()->where('source_type','account_verification')->where('source_id',$userId)->first();
        $sourceStatus=(string)($row->status??'pending');$updated=isset($row->updated_at)?Carbon::parse($row->updated_at):now();
        $followup=$existing?->status==='waiting_user'&&$existing?->waiting_since&&$updated->greaterThan($existing->waiting_since);
        $status=match(true){$sourceStatus==='approved'=>'completed',$sourceStatus==='rejected'=>'rejected',$followup=>'needs_followup',$sourceStatus==='needs_more_info'=>'waiting_user',default=>$existing?->assigned_to_user_id?'in_progress':'new'};
        $details=$this->jsonMap($row->details??null);$type=(string)($row->type??'account');$created=isset($row->created_at)?Carbon::parse($row->created_at):now();
        $govId=$this->resolveGovernorateIdFromName($details['governorate']??null);
        $sla=in_array($status,['waiting_user','completed','rejected'],true)?null:($followup?now()->addHours(24):($existing?->sla_due_at?:$created->copy()->addHours(24)));
        $resolution=match($sourceStatus){'approved'=>'approved','rejected'=>'rejected','needs_more_info'=>'documents_requested',default=>null};
        $task=$this->upsertTask('account_verification',$userId,'KYC-'.$userId,'تحقق حساب '.match($type){'owner'=>'مالك','broker'=>'دلال','office'=>'مكتب عقارات',default=>'مستخدم'},$user,$status,'normal',null,$existing?->assigned_to_user_id,$existing?->assigned_to_name_snapshot,$sla,$updated,['verification_type'=>$type,'verification_status'=>$sourceStatus,'resolution'=>$resolution,'governorate_id'=>$govId,'governorate'=>$details['governorate']??null],false);
        return $this->routeTask($task,$govId);
    }

    public function projectListing(Property|int $listing, array $duplicateEvidence = []): ?SupportTask
    {
        $property=$listing instanceof Property?$listing->fresh(['user']):Property::query()->with('user')->find($listing);
        if(!$property)return null;
        $existing=SupportTask::query()->where('source_type','listing_review')->where('source_id',$property->id)->first();
        $existingMeta=$existing?->metadata??[];
        $returnedCycle=in_array($existing?->status, ['waiting_user','completed','needs_followup'], true) && (($existingMeta['resolution']??null)==='returned_for_correction' || $existing?->status==='needs_followup');
        $status=match($property->review_status){
            'approved'=>'completed',
            'rejected_blocked','rejected_duplicate'=>'rejected',
            'returned_for_correction'=>'waiting_user',
            'under_review'=>'in_progress',
            'submitted'=>$returnedCycle?'needs_followup':($property->review_assigned_to_user_id?'in_progress':'new'),
            default=>'completed'
        };
        $closed=in_array($status,self::CLOSED_STATUSES,true);
        $submitted=$property->submitted_at?:$property->updated_at?:now();
        $sla = $closed || $status === 'waiting_user' ? null : $submitted->copy()->addHours(24);
        $assigneeId=$property->review_assigned_to_user_id ?: $existing?->assigned_to_user_id;
        $assigneeName=$assigneeId?($existing?->assigned_to_user_id===$assigneeId?$existing?->assigned_to_name_snapshot:User::query()->whereKey($assigneeId)->value('name')):null;
        $govId=$this->listingGovernorateId($property);
        $resolution=match($property->review_status){'approved'=>'approved','rejected_blocked'=>'rejected','rejected_duplicate'=>'rejected_duplicate','returned_for_correction'=>'returned_for_correction',default=>null};
        if ($closed || $property->duplicate_check_status === 'pending') {
            $duplicateEvidence = [
                'duplicate_detection_source' => null,
                'duplicate_detection_reason' => null,
                'duplicate_detection_signals' => [],
            ];
        }
        $task=$this->upsertTask('listing_review',$property->id,'LIST-'.$property->id,'تحقق نشر إعلان: '.$property->title,$property->user,$status,'normal',null,$assigneeId,$assigneeName,$sla,$property->updated_at,[
            'review_status'=>$property->review_status,'resolution'=>$resolution,'review_reason'=>$property->last_review_reason,
            'price'=>$property->price,'purpose'=>$property->purpose,'property_type'=>$property->type,'governorate_id'=>$govId,
        ] + $duplicateEvidence,false);
        return $this->routeTask($task,$govId);
    }

    public function projectSupportCase(SupportCase|int $supportCase): ?SupportTask
    {
        $case=$supportCase instanceof SupportCase?$supportCase->fresh():SupportCase::query()->find($supportCase);if(!$case || $case->channel === 'assistant')return null;
        if ($case->review_task_id) {
            $review = SupportTask::query()->where('source_type','listing_review')->find($case->review_task_id);
            if ($review) $review->forceFill(['metadata'=>array_merge($review->metadata ?? [], ['conversation_case_id'=>$case->id]),
                'last_activity_at'=>max($review->last_activity_at ?? $case->last_activity_at,$case->last_activity_at)])->save();
            return $review;
        }
        $type=$case->kind==='report'?'report':'support_ticket';$existing=SupportTask::query()->where('source_type',$type)->where('source_id',$case->id)->first();
        $status=match($case->status){'resolved'=>'completed','dismissed'=>'rejected','waiting_requester'=>'waiting_user','in_progress'=>$existing?->status==='waiting_user'?'needs_followup':($existing?->status==='waiting_internal'?'waiting_internal':'in_progress'),default=>$case->assigned_to_user_id?'in_progress':'new'};
        if($case->escalated_at&&!in_array($status,['completed','rejected','waiting_user'],true))$status='escalated';
        $priority=match($case->priority){'urgent','high'=>'urgent','low'=>'low',default=>'normal'};$severity=$case->kind==='report'?match($case->reason_code){'fraud','scam','impersonation','suspicious_documents','dangerous_content'=>'critical','abuse','privacy'=>'high','spam','duplicate'=>'low',default=>'medium'}:null;if($severity==='critical')$priority='urgent';
        $requester=$case->requester_user_id?User::query()->find($case->requester_user_id):null;$govId=$this->supportCaseGovernorateId($case,$requester);
        $resolution=match($case->status){'resolved'=>'resolved','dismissed'=>'dismissed','waiting_requester'=>'waiting_user',default=>null};
        $task=$this->upsertTask($type,$case->id,$case->reference,$case->subject === 'Conversation complaint' ? 'بلاغ عن محادثة' : $case->subject,$requester,$status,$priority,$severity,$case->assigned_to_user_id,$case->assigned_to_name_snapshot,$case->sla_due_at,$case->updated_at,['kind'=>$case->kind,'case_status'=>$case->status,'resolution'=>$resolution,'reason_code'=>$case->reason_code,'target_type'=>$case->target_type,'target_id'=>$case->target_id,'governorate_id'=>$govId],false);
        if($type==='report'&&$severity==='critical')$this->notifyCriticalReportManagers($task);
        return $this->routeTask($task,$govId);
    }


    public function resolveEscalation(User $actor, SupportTask $task, string $note, Request $request, bool $executiveOnly = false): SupportTask
    {
        $this->assertManager($actor);$this->assertTaskInActorScope($actor,$task);
        return DB::transaction(function()use($actor,$task,$note,$request,$executiveOnly):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);$this->assertTaskInActorScope($actor,$locked);
            if($locked->status!=='escalated')throw new ConflictHttpException('المهمة ليست في حالة تصعيد.');
            $metadata = $locked->metadata ?? [];
            $executive = $metadata['executive_escalation'] ?? null;
            if ($executiveOnly && $executive === null) {
                throw new ConflictHttpException('الحالة ليست بانتظار قرار المدير العام.');
            }
            if ($executive !== null) {
                abort_unless($actor->is_platform_owner || $actor->hasRole('super_admin'), 403);
                unset($metadata['executive_escalation']);
            }
            $metadata['escalation_resolution'] = $note;
            $metadata['escalation_resolved_at'] = now()->toIso8601String();
            $next=$locked->assigned_to_user_id?'in_progress':'new';$locked->forceFill(['status'=>$next,'metadata'=>$metadata,'last_activity_at'=>now()])->save();
            if(in_array($locked->source_type,['support_ticket','report'],true))SupportCase::query()->whereKey($locked->source_id)->update(['escalated_at'=>null,'last_activity_at'=>now(),'updated_at'=>now()]);
            $this->event($locked,$actor,'escalation_resolved','escalated',$next,['note'=>$note]);$this->audit->record($actor,'support_task.escalation_resolved',$locked,['note'=>$note],$request,$locked->requester_user_id);
            if($locked->assigned_to_user_id)$this->notifications->create((int)$locked->assigned_to_user_id,'support_escalation_resolved','تمت معالجة التصعيد',$note,'support_task',$locked->id,['task_id'=>$locked->id]);
            if (is_array($executive) && $locked->support_team_id) {
                $manager = (int) ($executive['manager_id'] ?? 0);
                $recipient = User::query()->find($manager);
                if ($recipient?->isActive() && $recipient->hasRole('support_manager')
                    && in_array((int) $locked->support_team_id, $this->managedTeamIds($recipient), true)
                    && $manager !== (int) $locked->assigned_to_user_id) {
                    $this->notifications->create($manager, 'support_escalation_resolved',
                        'وصل قرار المدير العام', $note, 'support_task', $locked->id, ['task_id' => $locked->id]);
                }
            }
            return $locked->fresh(['team','governorate']);
        });
    }

    public function forwardToExecutive(User $actor, SupportTask $task, string $reason, Request $request): SupportTask
    {
        abort_unless($actor->isActive() && $actor->hasRole('support_manager'), 403);
        return DB::transaction(function () use ($actor, $task, $reason, $request): SupportTask {
            $locked = SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $this->assertTaskInActorScope($actor, $locked);
            abort_unless(in_array((int) $locked->support_team_id, $this->managedTeamIds($actor), true), 403);
            $this->assertGenericTaskManagement($locked);
            if (!$locked->isActive()) throw new ConflictHttpException('المهمة مغلقة.');
            $metadata = $locked->metadata ?? [];
            if (isset($metadata['executive_escalation'])) {
                throw new ConflictHttpException('الحالة بانتظار قرار المدير العام.');
            }
            $from = $locked->status;
            $metadata['executive_escalation'] = [
                'manager_id' => (int) $actor->id,
                'reason' => $reason,
                'requested_at' => now()->toIso8601String(),
            ];
            $locked->forceFill([
                'status' => 'escalated', 'priority' => 'urgent',
                'escalated_by_user_id' => $actor->id, 'escalated_at' => now(),
                'escalation_reason' => $reason, 'last_activity_at' => now(), 'metadata' => $metadata,
            ])->save();
            if (in_array($locked->source_type, ['support_ticket', 'report'], true)) {
                SupportCase::query()->whereKey($locked->source_id)->update([
                    'escalated_at' => now(), 'priority' => 'urgent', 'last_activity_at' => now(),
                ]);
            }
            $this->event($locked, $actor, 'escalated_to_executive', $from, 'escalated', ['reason' => $reason]);
            $this->audit->record($actor, 'support_task.escalated_to_executive', $locked, ['reason' => $reason],
                $request, $locked->requester_user_id);
            $executives = User::query()->where('account_status', User::STATUS_ACTIVE)
                ->whereKeyNot($actor->id)->where(fn ($query) => $query->where('is_platform_owner', true)
                    ->orWhereHas('roles', fn ($roles) => $roles->where('key', 'super_admin')))->pluck('id');
            foreach ($executives as $recipient) {
                $this->notifications->create((int) $recipient, 'executive_support_decision', 'حالة تحتاج قرارك',
                    $locked->subject, 'executive_support_task', $locked->id);
            }

            return $locked->fresh(['team','governorate']);
        });
    }

    public function releaseTask(User $actor, SupportTask $task, Request $request): SupportTask
    {
        $this->assertManager($actor);$this->assertTaskInActorScope($actor,$task);
        $this->assertGenericTaskManagement($task);
        return DB::transaction(function()use($actor,$task,$request):SupportTask{
            $locked=SupportTask::query()->lockForUpdate()->findOrFail($task->id);$this->assertTaskInActorScope($actor,$locked);if(!$locked->isActive())throw new ConflictHttpException('المهمة مغلقة.');
            $fromUser=$locked->assigned_to_user_id;$from=$locked->status;$next=in_array($from,['in_progress','needs_followup','waiting_internal'],true)?'new':$from;
            $this->releaseSource($locked);$metadata=$locked->metadata??[];
            unset($metadata['manager_agent_mode'], $metadata['assignment_source']);
            $locked->forceFill(['assigned_to_user_id'=>null,'assigned_to_name_snapshot'=>null,'claimed_at'=>null,'status'=>$next,'metadata'=>$metadata,'last_activity_at'=>now()])->save();
            $this->event($locked,$actor,'released_to_inbox',$from,$next,['from_user_id'=>$fromUser]);$this->audit->record($actor,'support_task.released',$locked,['from_user_id'=>$fromUser],$request,$locked->requester_user_id);
            return $locked->fresh(['team','governorate']);
        });
    }

    public function redistributeUser(User $actor, User $member, Request $request): int
    {
        $this->assertManager($actor);$teamIds=$this->managedTeamIds($actor);$tasks=SupportTask::query()->whereIn('support_team_id',$teamIds)->where('assigned_to_user_id',$member->id)->where('source_type','!=',self::RECEIVABLE_FOLLOWUP)->whereIn('status',self::ACTIVE_STATUSES)->get();$count=0;
        foreach($tasks as $task){$this->releaseTask($actor,$task,$request);$count++;}return $count;
    }

    private function assertGenericTaskManagement(SupportTask $task): void
    {
        if ($task->source_type === self::RECEIVABLE_FOLLOWUP) {
            throw new ConflictHttpException('تُدار متابعة هذا المستحق من المالية.');
        }
    }

    public function teams(User $actor): array
    {
        abort_unless($this->isManager($actor) || $actor->hasPermission('users.manage_roles'), 403);
        $this->ensureSupportStaffMemberships();
        $canSeeAll = $actor->is_platform_owner || $actor->hasRole('super_admin')
            || (!$actor->hasRole('support_manager') && $actor->hasPermission('users.manage_roles'));
        $ids = $canSeeAll
            ? DB::table('support_teams')->where('is_active', true)->pluck('id')->all()
            : $this->managedTeamIds($actor);
        $memberCounts=DB::table('support_team_members')->whereIn('support_team_id',$ids)->where('member_role','agent')->selectRaw('support_team_id, count(*) as agents, sum(case when is_available then 1 else 0 end) as available_agents')->groupBy('support_team_id')->get()->keyBy('support_team_id');
        $taskCounts=SupportTask::query()->whereIn('support_team_id',$ids)->whereNotIn('source_type', ['contact_followup','archived_correction'])->whereIn('status',self::ACTIVE_STATUSES)->selectRaw("support_team_id, count(*) as open_tasks, sum(case when assigned_to_user_id is null and status in ('new','needs_followup') then 1 else 0 end) as unassigned")->groupBy('support_team_id')->get()->keyBy('support_team_id');
        return DB::table('support_teams as t')->leftJoin('governorates as g', 'g.id', '=', 't.governorate_id')
            ->leftJoin('users as manager', 'manager.id', '=', 't.manager_user_id')
            ->whereIn('t.id', $ids)->where('t.is_active', true)->orderByDesc('t.is_fallback')->orderBy('g.name_ar')
            ->get(['t.id', 't.code', 't.name_ar', 't.governorate_id', 'g.name_ar as governorate_name',
                't.is_fallback', 't.manager_user_id', 'manager.name as manager_name'])
            ->map(function ($team) use ($memberCounts, $taskCounts): array {
                $members = $memberCounts->get($team->id);
                $tasks = $taskCounts->get($team->id);

                return [
                    'id' => (int) $team->id,
                    'code' => $team->code,
                    'name' => $team->name_ar,
                    'governorate_id' => $team->governorate_id ? (int) $team->governorate_id : null,
                    'governorate_name' => $team->governorate_name,
                    'is_fallback' => (bool) $team->is_fallback,
                    'manager_user_id' => $team->manager_user_id ? (int) $team->manager_user_id : null,
                    'manager_name' => $team->manager_name,
                    'agents' => (int) ($members->agents ?? 0),
                    'available_agents' => (int) ($members->available_agents ?? 0),
                    'open_tasks' => (int) ($tasks->open_tasks ?? 0),
                    'unassigned' => (int) ($tasks->unassigned ?? 0),
                ];
            })->values()->all();
    }

    public function updateTeamMember(User $actor, User $member, int $teamId, bool $available, int $capacity, Request $request): void
    {
        $this->assertManager($actor);if(!$member->hasRole('support_agent'))throw ValidationException::withMessages(['user_id'=>['يمكن إدارة توزيع موظفي الدعم فقط من هذه الشاشة.']]);
        $managed = $this->managedTeamIds($actor);
        abort_unless(in_array($teamId, $managed, true), 403);
        $this->ensureSupportStaffMembership($member);
        $capacity = max(1, min(50, $capacity));
        DB::transaction(function()use($actor,$member,$teamId,$available,$capacity,$request):void{
            User::query()->whereKey($member->id)->lockForUpdate()->firstOrFail();
            abort_unless($member->isActive(), 422);
            DB::table('support_team_members')->updateOrInsert(
                ['support_team_id' => $teamId, 'user_id' => $member->id],
                fn (bool $exists) => ['member_role' => 'agent', 'is_available' => $available, 'capacity' => $capacity, 'updated_at' => now()]
                    + ($exists ? [] : ['joined_at' => now(), 'created_at' => now()])
            );
            $this->audit->record($actor,'support_team.member_updated',$member,['support_team_id'=>$teamId,'is_available'=>$available,'capacity'=>$capacity],$request,$member->id);
        }, 3);
    }

    private function ensureWorkspaceSeeded(): void
    {
        if(Schema::hasTable('support_tasks')&&!SupportTask::query()->exists())$this->syncSources();
    }

    private function ensureSupportStaffMembership(User $actor): void
    {
        if(!Schema::hasTable('support_team_members')||(! $actor->hasRole('support_agent')&&!$actor->hasRole('support_manager')))return;
        if(DB::table('support_team_members')->where('user_id',$actor->id)->exists())return;$fallback=$this->fallbackTeamId();if(!$fallback)return;
        $role=$actor->hasRole('support_agent')?'agent':'manager';DB::table('support_team_members')->insertOrIgnore(['support_team_id'=>$fallback,'user_id'=>$actor->id,'member_role'=>$role,'is_available'=>true,'capacity'=>10,'joined_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        if($actor->hasRole('support_manager'))DB::table('support_teams')->where('id',$fallback)->whereNull('manager_user_id')->update(['manager_user_id'=>$actor->id,'updated_at'=>now()]);
    }

    private function ensureSupportStaffMemberships(): void
    {
        if(!Schema::hasTable('support_team_members'))return;$users=User::query()->whereHas('roles',fn($q)=>$q->whereIn('roles.key',['support_agent','support_manager']))->get();foreach($users as $u)$this->ensureSupportStaffMembership($u);
    }

    private function managedTeamIds(User $actor): array
    {
        return app(SupportTeamRoutingService::class)->managedTeamIds($actor);
    }

    protected function actorTeamIds(User $actor, bool $actingAsAgent = false): array
    {
        $this->ensureSupportStaffMembership($actor);
        if ($this->isManager($actor) && (!$actingAsAgent || !$actor->hasRole('support_agent'))) {
            return $this->managedTeamIds($actor);
        }

        return app(SupportTeamRoutingService::class)->memberTeamIds($actor, $actingAsAgent);
    }

    protected function applyActorTeamScope(Builder $query, User $actor, bool $actingAsAgent = false): void
    {
        if (!Schema::hasColumn('support_tasks', 'support_team_id') || $actor->is_platform_owner || $actor->hasRole('super_admin')) return;

        $query->whereIn('support_team_id', $this->actorTeamIds($actor, $actingAsAgent));
    }

    protected function assertTaskInActorScope(User $actor, SupportTask $task, bool $actingAsAgent = false): void
    {
        abort_if(in_array($task->source_type, ['contact_followup','archived_correction'], true), 404);
        if (!Schema::hasColumn('support_tasks', 'support_team_id') || $actor->is_platform_owner || $actor->hasRole('super_admin')) return;

        abort_unless(in_array((int) $task->support_team_id, $this->actorTeamIds($actor, $actingAsAgent), true), 403);
        if ($task->source_type === self::RECEIVABLE_FOLLOWUP) {
            abort_unless($actor->hasPermission('payments.review'), 403);
            if ($this->isSupportAgent($actor) || $actingAsAgent) {
                abort_unless((int) $task->assigned_to_user_id === (int) $actor->id, 403);
            }
        }
        if ($this->isSupportAgent($actor) || ($actingAsAgent && $actor->hasRole('support_agent'))) {
            $type = $task->source_type === self::RECEIVABLE_FOLLOWUP ? 'payment_review' : $task->source_type;
            abort_unless(app(SupportTeamRoutingService::class)->eligibleAgents($type)
                ->where('team.id',$task->support_team_id)->where('member.user_id',$actor->id)->exists(), 403);
        }
    }

    public function governorateIds(User $actor, bool $actingAsAgent = false): array
    {
        if (!Schema::hasTable('support_teams')) return [];

        return DB::table('support_teams')->whereIn('id', $this->actorTeamIds($actor, $actingAsAgent))
            ->whereNotNull('governorate_id')->distinct()->pluck('governorate_id')
            ->map(fn ($id) => (int) $id)->all();
    }

    private function assertClaimCapacity(User $actor, SupportTask $task, bool $actingAsAgent): void
    {
        if ($this->isManager($actor) && !$actingAsAgent) {
            throw new ConflictHttpException('فعّل وضع «العمل كموظف دعم» قبل استلام مهمة.');
        }
        if ((int) $task->assigned_to_user_id === (int) $actor->id) return;

        $capacity = 10;
        if ($actor->hasRole('support_agent') && !$actor->is_platform_owner && !$actor->hasRole('super_admin')) {
            $member = DB::table('support_team_members')->where('user_id', $actor->id)
                ->where('support_team_id', $task->support_team_id)->where('member_role', 'agent')->first();
            if (!$member || !$member->is_available) {
                throw new ConflictHttpException('حالتك غير متاحة لاستلام مهام جديدة في هذا الفريق.');
            }
            $capacity = max(1, (int) $member->capacity);
        }
        $open = SupportTask::query()->where('assigned_to_user_id', $actor->id)->whereNotIn('source_type', ['contact_followup','archived_correction'])->whereIn('status', self::ACTIVE_STATUSES)->count();
        if ($open >= $capacity) {
            throw new ConflictHttpException('وصلت للحد الحالي من المهام المفتوحة. أكمل بعض مهامك أو اطلب من المدير إعادة التوزيع.');
        }
    }

    private function assertAssigneeCanReceive(User $actor, SupportTask $task, User $assignee): void
    {
        if (!$assignee->hasRole('support_agent') && $assignee->hasRole('support_manager')) {
            abort_unless(in_array((int)$task->support_team_id, $this->managedTeamIds($assignee), true), 422);
            return;
        }
        $this->ensureSupportStaffMembership($assignee);
        $eligible = app(SupportTeamRoutingService::class)->eligibleAgents($task->source_type, true)
            ->where('team.id',$task->support_team_id)->where('member.user_id',$assignee->id)->exists();
        if (!$eligible) throw ValidationException::withMessages(['user_id'=>['الموظف غير متاح أو غير مخوّل بهذا النوع في الفريق المسؤول.']]);
    }

    private function fallbackTeamId(): ?int
    {
        return app(SupportTeamRoutingService::class)->fallbackTeamId();
    }

    private function routeTask(SupportTask $task, ?int $governorateId): SupportTask
    {
        return app(SupportTeamRoutingService::class)->route($task, $governorateId);
    }

    private function governorateIdFromMetadata(array $metadata): ?int
    {
        if(!empty($metadata['governorate_id']))return (int)$metadata['governorate_id'];return $this->resolveGovernorateIdFromName($metadata['governorate']??null);
    }

    private function resolveGovernorateIdFromName(mixed $name): ?int
    {
        return app(SupportTeamRoutingService::class)->governorateIdFromName($name);
    }

    private function listingGovernorateId(Property $property): ?int
    {
        return app(SupportTeamRoutingService::class)->listingGovernorateId($property);
    }

    private function supportCaseGovernorateId(SupportCase $case, ?User $requester): ?int
    {
        $targetPropertyId = $case->target_id ? match ($case->target_type) {
            'property', 'listing', 'property_listing' => $case->target_id,
            'comment' => ListingComment::query()->whereKey($case->target_id)->value('property_id'),
            'rating' => AdvertiserRating::query()->whereKey($case->target_id)->value('source_property_id'),
            'conversation_thread' => MessageThread::query()->whereKey($case->target_id)->value('property_id'),
            'broker_deal_outcome' => BrokerDealOutcome::query()->whereKey($case->target_id)->value('property_id'),
            default => null,
        } : null;
        $propertyId = $case->context_property_id ?? $targetPropertyId;
        $governorate = $propertyId ? app(SupportTeamRoutingService::class)
            ->listingGovernorateId(Property::query()->find($propertyId)) : null;
        if ($governorate === null && $case->kind === 'report' && $case->target_type === 'advertiser') {
            $governorate = $this->resolveGovernorateIdFromName(
                User::query()->whereKey($case->target_id)->value('marketplace_governorate')
            );
        }
        if ($propertyId || $governorate !== null || !$requester) return $governorate;

        $governorate = $this->resolveGovernorateIdFromName($requester->marketplace_governorate);
        if ($governorate !== null || !Schema::hasTable('account_verification_profiles')) return $governorate;

        $details = DB::table('account_verification_profiles')->where('user_id', $requester->id)->value('details');

        return $this->resolveGovernorateIdFromName($this->jsonMap($details)['governorate'] ?? null);
    }

    private function jsonMap(mixed $value): array
    {
        if(is_array($value))return $value;if(is_object($value))return (array)$value;if(is_string($value)){try{$decoded=json_decode($value,true,512,JSON_THROW_ON_ERROR);return is_array($decoded)?$decoded:[];}catch(\Throwable){}}return [];
    }

    private function releaseSource(SupportTask $task): void
    {
        if($task->source_type==='payment_review'){PropertyPayment::query()->whereKey($task->source_id)->where('status','under_review')->update(['status'=>'proof_submitted','updated_at'=>now()]);return;}
        if ($task->source_type === 'listing_review') {
            $listing = Property::query()->lockForUpdate()->find($task->source_id);
            if (!$listing || !in_array($listing->review_status, ['submitted', 'under_review', 'returned_for_correction'], true)) return;
            $changes = ['review_assigned_to_user_id' => null, 'review_assigned_at' => null, 'updated_at' => now()];
            if ($listing->review_status === 'under_review') {
                $changes += ['review_status' => 'submitted', 'status' => 'pending'];
            }
            Property::query()->whereKey($listing->id)->update($changes);
            return;
        }
        if(in_array($task->source_type,['support_ticket','report'],true)){$case=SupportCase::query()->find($task->source_id);if(!$case)return;$status=$case->status==='in_progress'?'open':$case->status;$case->forceFill(['status'=>$status,'assigned_to_user_id'=>null,'assigned_to_name_snapshot'=>null,'last_activity_at'=>now()])->save();}
    }

    public function notifyDealPriceConfirmationDue(SupportTask $task, int $dealId): bool
    {
        $this->ensureSupportStaffMemberships();
        $teamMembers = DB::table('support_team_members')->where('support_team_id', $task->support_team_id)->select('user_id');
        $teamManager = DB::table('support_teams')->where('id', $task->support_team_id)->value('manager_user_id');
        $recipients = User::query()->where('account_status', User::STATUS_ACTIVE)->where(function ($query) use ($teamMembers, $teamManager): void {
            $query->whereIn('id', $teamMembers)->orWhere('id', $teamManager)->orWhere('is_platform_owner', true)
                ->orWhereHas('roles', fn ($roles) => $roles->where('roles.key', 'super_admin'));
        })->get();
        $sent = false;
        foreach ($recipients as $recipient) {
            $manager = $this->isManager($recipient);
            if (!$recipient->hasPermission('support.handle_reports') || (!$manager && !$this->isSupportAgent($recipient))) continue;
            $scope = $manager ? 'all' : ($task->assigned_to_user_id ? 'mine' : 'inbox');
            if (!$this->queryFor($recipient, ['scope' => $scope])->whereKey($task->id)->exists()) continue;
            $notice = $this->notifications->create((int) $recipient->id, 'support_deal_confirmation_reminder',
                'تأكيد سعر الصفقة ينتظر المتابعة', 'مرّ ٢٤ ساعة على طلب تأكيد السعر. تابع العميل من الطلب نفسه.',
                'support_task', $task->id, ['task_id' => $task->id, 'source_id' => $task->source_id, 'deal_id' => $dealId],
                deliverPush: false);
            $sent = $sent || $notice !== null;
        }
        return $sent;
    }

    private function notifyTaskManagers(SupportTask $task, string $title, string $body): void
    {
        if(!Schema::hasTable('support_teams'))return;$ids=[];$manager=DB::table('support_teams')->where('id',$task->support_team_id)->value('manager_user_id');if($manager)$ids[]=(int)$manager;$memberManagers=DB::table('support_team_members')->where('support_team_id',$task->support_team_id)->where('member_role','manager')->pluck('user_id')->map(fn($id)=>(int)$id)->all();$ids=array_values(array_unique(array_merge($ids,$memberManagers)));foreach($ids as $id){if($id===(int)$task->assigned_to_user_id)continue;$this->notifications->create($id,'support_task_escalated',$title,$body,'support_task',$task->id,['task_id'=>$task->id,'source_type'=>$task->source_type]);}
    }

    private function event(SupportTask $task, ?User $actor, string $event, ?string $from, ?string $to, array $metadata=[]): void
    {
        SupportTaskEvent::query()->create([
            'support_task_id'=>$task->id,'actor_user_id'=>$actor?->id,
            'actor_name_snapshot'=>$actor?->name,'event'=>$event,
            'from_status'=>$from,'to_status'=>$to,'metadata'=>$metadata?:null,'created_at'=>now(),
        ]);
    }
}
