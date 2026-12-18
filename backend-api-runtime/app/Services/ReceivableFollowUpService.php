<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportCase;
use App\Models\SupportTask;
use App\Models\SupportTaskEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ReceivableFollowUpService
{
    public const SOURCE_TYPE = 'receivable_followup';

    public function __construct(
        private readonly SupportTeamRoutingService $routing,
        private readonly AuditLogService $audit,
        private readonly UserNotificationService $notifications,
        private readonly PropertyGovernorates $governorates,
    ) {}

    public function overview(?int $governorateId = null, string $period = '30d'): array
    {
        $outstanding = $this->outstanding($governorateId);
        $unassigned = (clone $outstanding)->brokerDebts()->whereExists(fn ($task) => $task->selectRaw('1')
            ->from('support_tasks')
            ->where('source_type', self::SOURCE_TYPE)
            ->whereColumn('source_id', 'property_platform_receivables.id')
            ->whereNull('assigned_to_user_id')
            ->whereIn('status', SupportTaskService::INBOX_STATUSES))
            ->orderBy('due_at')->orderBy('id');
        $rows = $this->workspaceRows((clone $unassigned)->limit(250)->get());
        $actionable = $rows->first();

        return [
            'outstanding_amounts' => (object) CurrencyTotals::sum($outstanding->toBase(), 'amount_total - amount_paid'),
            'confirmed_amounts' => (object) $this->confirmedAmounts([
                'governorate_id' => $governorateId,
                'period' => $period,
            ]),
            'unassigned_receivables_count' => $unassigned->count(),
            'unassigned_receivables' => $rows,
            'unassigned_receivable_id' => $actionable['id'] ?? null,
            'unassigned_receivable_reference' => $actionable['reference'] ?? null,
        ];
    }

    public function workspace(User $actor, array $filters): ?array
    {
        if (!$this->isExecutive($actor)) return null;

        $outstanding = $this->outstanding(isset($filters['governorate_id']) ? (int) $filters['governorate_id'] : null)
            ->when(!empty($filters['property_type']), fn (Builder $query) => $query
                ->whereIn('property_id', Property::query()->where('type', $filters['property_type'])->select('id')))
            ->whereHas('financialTerm', function ($term) use ($filters): void {
                if (!empty($filters['transaction_type'])) {
                    $term->where('transaction_type', $filters['transaction_type']);
                }
                if (!empty($filters['advertiser_type'])) {
                    $term->where('advertiser_type', $filters['advertiser_type']);
                }
            });
        $visible = clone $outstanding;
        if (($filters['debtor_group'] ?? null) === 'broker') $visible->brokerDebts();
        if (($filters['debtor_group'] ?? null) === 'user') $visible->whereIn('debtor_role', ['buyer', 'renter']);
        if (!empty($filters['receivable_status'])) $this->filterStatus($visible, $filters['receivable_status']);
        $rows = $visible->orderBy('due_at')->orderBy('id')->limit(250)->get();

        return [
            'outstanding_amounts' => (object) CurrencyTotals::sum($outstanding->toBase(), 'amount_total - amount_paid'),
            'outstanding_broker_amounts' => (object) CurrencyTotals::sum((clone $outstanding)->brokerDebts()->toBase(), 'amount_total - amount_paid'),
            'outstanding_user_amounts' => (object) CurrencyTotals::sum((clone $outstanding)->whereIn('debtor_role', ['buyer', 'renter'])->toBase(), 'amount_total - amount_paid'),
            'confirmed_amounts' => (object) $this->confirmedAmounts($filters),
            'receivables' => $this->workspaceRows($rows),
        ];
    }

    private function filterStatus(Builder $rows, string $status): void
    {
        $pending = $this->pendingPayments()->selectRaw('1')
            ->whereColumn('deal_financial_term_id', 'property_platform_receivables.deal_financial_term_id');
        if ($status === 'under_review') {
            $rows->where(fn (Builder $row) => $row->where('status', 'under_review')->orWhereExists($pending));
            return;
        }
        $rows->whereNotExists($pending);
        if ($status === 'open') {
            $rows->where('status', 'open')->where(fn (Builder $date) => $date->whereNull('due_at')->orWhere('due_at', '>', now()));
        } elseif ($status === 'overdue') {
            $rows->where(fn (Builder $row) => $row->where('status', 'overdue')
                ->orWhere(fn (Builder $late) => $late->where('status', 'open')->where('due_at', '<=', now())));
        } else {
            $rows->where('status', $status);
        }
    }

    public function supportWorkspace(User $actor): array
    {
        abort_unless($actor->isActive() && $actor->hasPermission('payments.review'), 403);
        if (!$this->isExecutive($actor)) {
            $this->routing->ensureSupportAgent($actor);
            abort_unless($this->routing->eligibleAgents('payment_review')->where('member.user_id', $actor->id)->exists(), 403);
        }

        $rows = $this->outstanding(null)->where(function (Builder $query) use ($actor): void {
            $query->whereIn('debtor_role', ['buyer', 'renter'])
                ->orWhereExists(fn ($task) => $task->selectRaw('1')->from('support_tasks')
                    ->where('source_type', self::SOURCE_TYPE)
                    ->whereColumn('source_id', 'property_platform_receivables.id')
                    ->when(!$this->isExecutive($actor), fn ($brokerTask) => $brokerTask->where(fn ($visible) => $visible
                        ->where('assigned_to_user_id', $actor->id)
                        ->orWhere(fn ($inbox) => $inbox->whereNull('assigned_to_user_id')->whereIn('status', SupportTaskService::INBOX_STATUSES)))));
        })->orderByDesc('created_at')->limit(250)->get();

        return $this->workspaceRows($rows, $actor)->all();
    }

    private function workspaceRows(\Illuminate\Database\Eloquent\Collection $rows, ?User $actor = null): \Illuminate\Support\Collection
    {
        $rows->load(['advertiser:id,name,account_status', 'debtor:id,name,account_status']);
        $properties = Property::query()->whereIn('id', $rows->pluck('property_id'))->pluck('title', 'id');
        $tasks = SupportTask::query()->where('source_type', self::SOURCE_TYPE)
            ->whereIn('source_id', $rows->modelKeys())->with(['assignee:id,name', 'governorate:id,name_ar'])->get()->keyBy('source_id');
        $pending = $this->pendingPayments()->whereIn('deal_financial_term_id', $rows->pluck('deal_financial_term_id'))
            ->orderBy('id')->get(['id', 'deal_financial_term_id'])->pluck('id', 'deal_financial_term_id');
        $receiptTasks = $this->reviewTasks($pending->values());

        return $rows->map(function (PropertyPlatformReceivable $row) use ($tasks, $properties, $pending, $receiptTasks, $actor): array {
            $paymentId = $pending->get($row->deal_financial_term_id);
            $receiptTaskId = $this->visibleReceiptTaskId($receiptTasks->get($paymentId), $actor);

            return $this->receivableData($row, $tasks->get($row->id)) + [
                'property_title' => $properties->get($row->property_id),
                'awaiting_review' => $paymentId !== null,
                'pending_payment_id' => $paymentId,
                'pending_payment_task_id' => $receiptTaskId,
                'can_review_receipt' => $receiptTaskId !== null,
            ];
        });
    }

    private function pendingPayments(): \Illuminate\Database\Query\Builder
    {
        return DB::table('property_payments')->where('mode', 'platform_receivable')
            ->whereIn('status', ['proof_submitted', 'under_review']);
    }

    private function reviewTasks(iterable $paymentIds): \Illuminate\Support\Collection
    {
        return SupportTask::query()->where('source_type', 'payment_review')->whereIn('source_id', $paymentIds)
            ->get(['id', 'source_id', 'assigned_to_user_id', 'status'])->keyBy('source_id');
    }

    private function visibleReceiptTaskId(?SupportTask $task, ?User $actor): ?int
    {
        if (!$task) return null;
        if (!$actor || $this->isExecutive($actor) || (int) $task->assigned_to_user_id === (int) $actor->id
            || (!$task->assigned_to_user_id && in_array($task->status, SupportTaskService::INBOX_STATUSES, true))) {
            return (int) $task->id;
        }
        return null;
    }

    /** The reminder transaction holds the receivable lock until the task and notification are saved. */
    public function projectOverdue(PropertyPlatformReceivable $due): SupportTask
    {
        $task = $this->task($due)->lockForUpdate()->first();
        if ($task) return $task;

        $task = SupportTask::query()->create([
            'source_type' => self::SOURCE_TYPE,
            'source_id' => $due->id,
            'source_reference' => $due->reference,
            'subject' => 'متابعة مستحق '.$due->reference,
            'requester_user_id' => $due->debtorId(),
            'requester_name_snapshot' => ($due->debtor ?? $due->advertiser)?->name,
            'status' => 'new',
            'priority' => 'normal',
            'governorate_id' => $this->governorateId($due),
            'support_team_id' => $this->routing->fallbackTeamId(),
            'sla_due_at' => now()->addHour(),
            'last_activity_at' => now(),
            'source_updated_at' => $due->updated_at,
            'metadata' => [
                'property_id' => $due->property_id,
                'property_title' => Property::query()->whereKey($due->property_id)->value('title'),
                'due_at' => $due->due_at?->toIso8601String(),
                'currency' => $due->currency,
                'initial_remaining_amount' => round($due->amount_total - $due->amount_paid, 2),
            ],
        ]);
        $this->event($task, null, 'receivable_became_overdue', null, ['receivable_id' => $due->id]);

        return $task;
    }

    public function remind(User $actor, PropertyPlatformReceivable $receivable, string $message, string $clientKey, Request $request): array
    {
        abort_unless($actor->isActive() && $actor->hasPermission('payments.review'), 403);
        return DB::transaction(function () use ($actor, $receivable, $message, $clientKey, $request): array {
            $debtor = User::query()->whereKey($receivable->debtorId())->lockForUpdate()->firstOrFail();
            $due = PropertyPlatformReceivable::query()->owedBy($debtor->id)->lockForUpdate()->findOrFail($receivable->id);
            $task = $this->task($due)->lockForUpdate()->firstOrFail();
            abort_unless((int) $task->assigned_to_user_id === (int) $actor->id && $task->claimed_at
                && $this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $actor->id)->exists(), 403);
            abort_unless($this->isOutstanding($due) && $task->isActive(), 409);
            $awaitingReview = $this->pendingPayments()->where('deal_financial_term_id', $due->deal_financial_term_id)->exists();
            abort_if($awaitingReview, 409, 'إيصال سداد هذا المستحق قيد المراجعة.');
            abort_if($debtor->account_status === User::STATUS_DELETED || !in_array($due->status, ['open', 'overdue'], true),
                409, 'هذا المستحق غير مؤهل لإرسال تذكير إلى الحساب.');

            $case = SupportCase::query()->where('review_task_id', $task->id)->where('target_type', self::SOURCE_TYPE)
                ->where('target_id', $due->id)->lockForUpdate()->firstOrFail();
            $cases = app(SupportCaseService::class);
            if (!$cases->sentMessage($case, $actor, $clientKey, $message)) {
                $cases->staffReply($actor, $case, $message, $request, $clientKey, notify: false);
                $this->sendReminderNotice($due, $task, $case, $message, $actor);
                $task->forceFill(['last_activity_at' => now()])->save();
                $this->event($task, $actor, 'receivable_reminder_sent', $task->status, ['support_case_id' => $case->id]);
            }

            return ['receivable_id' => $due->id, 'task_id' => $task->id, 'support_case_id' => $case->id];
        }, 3);
    }

    public function sendReminderNotice(PropertyPlatformReceivable $due, SupportTask $task, SupportCase $case, string $message, ?User $sender = null): void
    {
        $this->notifications->create($due->debtorId(), 'platform_receivable_reminder', 'تذكير بمستحق المنصة',
            $message, 'property_platform_receivable', $due->id, array_filter([
                'receivable_id' => $due->id,
                'follow_up_task_id' => $task->id,
                'support_case_id' => $case->id,
                'remaining_amount' => round($due->amount_total - $due->amount_paid, 2),
                'currency' => $due->currency,
                'sender_name' => $sender?->name,
            ], fn ($value) => $value !== null));
    }

    /** Aggregate report for executive analysis, without debtor or payment records. */
    public function executiveTotals(CarbonInterface $from, CarbonInterface $until): array
    {
        return [
            'outstanding' => CurrencyTotals::sum($this->outstanding(null)->toBase(), 'amount_total - amount_paid'),
            'confirmed' => $this->confirmedAmounts([], [$from, $until]),
        ];
    }

    private function confirmedAmounts(array $filters, ?array $range = null): array
    {
        $payments = DB::table('property_payments as pay')
            ->join('property_deal_financial_terms as term', 'term.id', '=', 'pay.deal_financial_term_id')
            ->where('pay.status', 'confirmed');

        if (!empty($filters['transaction_type'])) {
            $payments->where('term.transaction_type', $filters['transaction_type']);
        }
        if (!empty($filters['advertiser_type'])) {
            $payments->where('term.advertiser_type', $filters['advertiser_type']);
        }
        if (!empty($filters['property_type'])) {
            $payments->whereIn('pay.property_id', Property::query()->where('type', $filters['property_type'])->select('id'));
        }
        if (isset($filters['governorate_id'])) {
            $payments->whereIn('pay.property_id', $this->governorates->ids([(int) $filters['governorate_id']]));
        }

        $period = $filters['period'] ?? '30d';
        if ($range !== null) {
            $payments->where('pay.confirmed_at', '>=', $range[0])->where('pay.confirmed_at', '<', $range[1]);
        } elseif ($period !== 'all') {
            $today = Carbon::today('Asia/Aden');
            $from = (clone $today)->subDays(match ($period) { '7d' => 6, '30d' => 29, default => 0 });
            $payments->where('pay.confirmed_at', '>=', $from->utc())
                ->where('pay.confirmed_at', '<', $today->addDay()->utc());
        }

        return CurrencyTotals::sum($payments, 'pay.required_amount', 'pay.currency');
    }

    public function detail(User $actor, PropertyPlatformReceivable $receivable): array
    {
        $task = $this->task($receivable)->with(['assignee:id,name', 'governorate:id,name_ar'])->first();
        $executive = $this->isExecutive($actor);
        $scopedManager = $task && $actor->hasPermission('payments.review')
            && in_array((int) $task->support_team_id, $this->routing->managedTeamIds($actor), true);
        $scopedAgent = $task && (int) $task->assigned_to_user_id === (int) $actor->id
            && $this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $actor->id)->exists();
        $visibleUserDebt = $receivable->debtorRole() !== 'broker' && $actor->hasPermission('payments.review')
            && $this->routing->eligibleAgents('payment_review')->where('member.user_id', $actor->id)->exists();
        abort_unless($actor->isActive() && ($executive || $scopedManager || $scopedAgent || $visibleUserDebt), 403);

        $data = $this->receivableData($receivable, $task);
        $outstanding = $this->isOutstanding($receivable);
        $assigned = $task?->assigned_to_user_id
            && $this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $task->assigned_to_user_id)->exists();
        $assignable = $executive && $outstanding && $task?->isActive() && !$assigned;
        $pendingPaymentId = $this->pendingPayments()->where('deal_financial_term_id', $receivable->deal_financial_term_id)
            ->latest('id')->value('id');
        $receiptTaskId = $pendingPaymentId ? $this->visibleReceiptTaskId($this->reviewTasks([$pendingPaymentId])->get($pendingPaymentId), $actor) : null;
        $canContactDebtor = !$data['debtor_account_deleted'] && $scopedAgent && $task->claimed_at !== null && $task->isActive()
            && !empty($task->metadata['conversation_case_id']);
        $candidates = [];
        if ($assignable) {
            $teamId = $this->routing->fallbackTeamId();
            $candidates = $this->eligibleAgents($teamId, true)
                ->where('member.user_id', '<>', $actor->id)
                ->orderBy('staff_user.name')->orderBy('staff_user.id')
                ->get(['staff_user.id', 'staff_user.name'])->all();
        }

        return $data + [
            'property_title' => Property::query()->whereKey($receivable->property_id)->value('title'),
            'amount_total' => $receivable->amount_total,
            'amount_paid' => $receivable->amount_paid,
            'status' => $receivable->status,
            'awaiting_review' => $pendingPaymentId !== null,
            'pending_payment_id' => $pendingPaymentId,
            'pending_payment_task_id' => $receiptTaskId,
            'can_review_receipt' => $receiptTaskId !== null,
            'can_contact_debtor' => $canContactDebtor,
            'can_remind' => $canContactDebtor && $outstanding && $pendingPaymentId === null
                && in_array($receivable->status, ['open', 'overdue'], true),
            'can_assign' => $assignable && $candidates !== [],
            'assignment_unavailable' => $assignable && $candidates === [],
            'can_message' => $executive && $outstanding && $task?->isActive() && $assigned
                && (int) $task->assigned_to_user_id !== (int) $actor->id,
            'candidates' => $candidates,
        ];
    }

    public function assign(User $actor, PropertyPlatformReceivable $receivable, int $employeeId, Request $request): array
    {
        abort_unless($actor->isActive() && $this->isExecutive($actor), 403);

        return DB::transaction(function () use ($actor, $receivable, $employeeId, $request): array {
            $due = PropertyPlatformReceivable::query()->lockForUpdate()->findOrFail($receivable->id);
            $task = $this->task($due)->lockForUpdate()->first();
            $formerEmployeeId = $task?->assigned_to_user_id;
            if ($formerEmployeeId) {
                if ((int) $formerEmployeeId === $employeeId) {
                    return $this->detail($actor, $due);
                }

                if ($this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $formerEmployeeId)->exists()) {
                    throw new ConflictHttpException('أُسندت متابعة المستحق لموظف آخر.');
                }
            }

            if (!$this->isOutstanding($due) || !$task?->isActive()) {
                throw new ConflictHttpException('المستحق غير متاح للإسناد.');
            }

            $governorateId = $this->governorateId($due);
            $teamId = $this->routing->fallbackTeamId();
            $employee = $this->eligibleAgents($teamId, true)->where('member.user_id', $employeeId)
                ->where('member.user_id', '<>', $actor->id)
                ->first(['staff_user.id', 'staff_user.name']);
            abort_unless($employee, 422, 'اختر موظفًا مخوّلًا بمتابعة المستحق.');

            $from = $task->status;
            $task->forceFill([
                'source_type' => self::SOURCE_TYPE,
                'source_id' => $due->id,
                'source_reference' => $due->reference,
                'subject' => 'متابعة مستحق '.$due->reference,
                'requester_user_id' => $due->debtorId(),
                'requester_name_snapshot' => ($due->debtor ?? $due->advertiser)?->name,
                'status' => 'in_progress',
                'priority' => $task->priority ?? 'normal',
                'governorate_id' => $governorateId,
                'support_team_id' => $teamId,
                'assigned_to_user_id' => $employee->id,
                'assigned_to_name_snapshot' => $employee->name,
                'claimed_at' => null,
                'sla_due_at' => now()->addHour(),
                'last_activity_at' => now(),
                'source_updated_at' => $due->updated_at,
                'metadata' => array_merge($task->metadata ?? [], [
                    'assignment_source' => 'assigned',
                    'property_id' => $due->property_id,
                ]),
            ])->save();

            SupportCase::query()->where('review_task_id', $task->id)->where('target_type', self::SOURCE_TYPE)
                ->where('target_id', $due->id)->update([
                    'assigned_to_user_id' => $employee->id,
                    'assigned_to_name_snapshot' => $employee->name,
                    'status' => 'in_progress',
                    'updated_at' => now(),
                ]);
            $this->event($task, $actor, 'assigned', $from, ['from_user_id' => $formerEmployeeId, 'to_user_id' => $employee->id]);
            $this->audit->record($actor, 'finance.receivable_followup_assigned', $task, [
                'receivable_id' => $due->id,
                'to_user_id' => $employee->id,
            ], $request, $due->debtorId());
            $this->notifications->create((int) $employee->id, 'support_task_assigned',
                'أُسندت إليك متابعة مستحق', 'افتح المهمة من قائمة المهام المسندة إليك.',
                'support_task', $task->id, ['task_id' => $task->id, 'source_type' => self::SOURCE_TYPE, 'destination' => 'my_tasks']);

            return $this->detail($actor, $due);
        }, 3);
    }

    /** The staff message endpoint holds this lock until thread creation finishes. */
    public function taskForConversation(User $actor, PropertyPlatformReceivable $receivable): SupportTask
    {
        abort_unless($actor->isActive() && $this->isExecutive($actor), 403);
        $due = PropertyPlatformReceivable::query()->lockForUpdate()->findOrFail($receivable->id);
        $task = $this->task($due)->lockForUpdate()->firstOrFail();
        abort_unless($this->isOutstanding($due) && $task->isActive() && $task->assigned_to_user_id
            && $this->eligibleAgents((int) $task->support_team_id)
                ->where('member.user_id', $task->assigned_to_user_id)->exists(), 404);

        return $task;
    }

    /** Called by the existing payment confirmation transaction. */
    public function markSettled(PropertyPlatformReceivable $receivable, User $actor): void
    {
        app(ExecutiveAccountRestrictionService::class)->liftPaid($receivable, $actor);
        $task = $this->task($receivable)->lockForUpdate()->first();
        if (!$task || !$task->isActive()) return;

        $from = $task->status;
        $task->forceFill([
            'status' => 'completed',
            'last_activity_at' => now(),
            'source_updated_at' => $receivable->updated_at,
            'completed_at' => now(),
            'sla_due_at' => null,
        ])->save();
        $this->event($task, $actor, 'receivable_paid', $from, ['receivable_id' => $receivable->id]);
        SupportCase::query()->where('review_task_id', $task->id)->where('target_type', self::SOURCE_TYPE)
            ->where('target_id', $receivable->id)->whereIn('status', SupportCaseService::ACTIVE_STATUSES)
            ->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
    }

    private function outstanding(?int $governorateId): Builder
    {
        return PropertyPlatformReceivable::query()->outstanding()->when($governorateId !== null,
            fn (Builder $query) => $query->whereIn('property_id', $this->governorates->ids([$governorateId])));
    }

    private function isOutstanding(PropertyPlatformReceivable $receivable): bool
    {
        return in_array($receivable->status, ['open', 'under_review', 'overdue', 'disputed'], true)
            && $receivable->amount_paid < $receivable->amount_total;
    }

    private function governorateId(PropertyPlatformReceivable $receivable): ?int
    {
        return $this->routing->listingGovernorateId(Property::query()->find($receivable->property_id));
    }

    private function task(PropertyPlatformReceivable $receivable): Builder
    {
        return SupportTask::query()->where('source_type', self::SOURCE_TYPE)->where('source_id', $receivable->id);
    }

    private function eligibleAgents(?int $teamId, bool $available = false): \Illuminate\Database\Query\Builder
    {
        return $this->routing->eligibleAgents('payment_review', $available)->where('team.id', $teamId);
    }

    private function isExecutive(User $actor): bool
    {
        return $actor->is_platform_owner || $actor->hasRole('super_admin');
    }

    private function receivableData(PropertyPlatformReceivable $receivable, ?SupportTask $task): array
    {
        $debtor = $receivable->debtor ?? $receivable->advertiser;
        return [
            'id' => $receivable->id,
            'reference' => $receivable->reference,
            'debtor_id' => $receivable->debtorId(),
            'debtor_name' => $debtor?->name,
            'debtor_account_deleted' => $debtor?->account_status === User::STATUS_DELETED,
            'debtor_role' => $receivable->debtorRole(),
            'status' => $receivable->status,
            'remaining_amount' => round(max(0, $receivable->amount_total - $receivable->amount_paid), 2),
            'currency' => $receivable->currency,
            'due_at' => $receivable->due_at?->toIso8601String(),
            'governorate_id' => $task?->governorate_id,
            'governorate_name' => $task?->governorate?->name_ar,
            'task_id' => $task?->id,
            'support_case_id' => $task?->metadata['conversation_case_id'] ?? null,
            'assigned_to_user_id' => $task?->assigned_to_user_id,
            'claimed_at' => $task?->claimed_at?->toIso8601String(),
            'assignee_name' => $task?->assignee?->name ?? $task?->assigned_to_name_snapshot,
        ];
    }

    private function event(SupportTask $task, ?User $actor, string $action, ?string $from, array $metadata): void
    {
        SupportTaskEvent::query()->create([
            'support_task_id' => $task->id,
            'actor_user_id' => $actor?->id,
            'actor_name_snapshot' => $actor?->name,
            'event' => $action,
            'from_status' => $from,
            'to_status' => $task->status,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
