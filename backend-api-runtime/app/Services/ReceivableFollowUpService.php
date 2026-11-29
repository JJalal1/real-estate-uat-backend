<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportTask;
use App\Models\SupportTaskEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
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
    ) {}

    public function overview(?int $governorateId = null): array
    {
        $outstanding = $this->outstanding($governorateId);
        $unassigned = (clone $outstanding)->whereNotExists(fn ($task) => $task->selectRaw('1')
            ->from('support_tasks')
            ->where('source_type', self::SOURCE_TYPE)
            ->whereColumn('source_id', 'property_platform_receivables.id')
            ->whereNotNull('assigned_to_user_id')
            ->whereExists($this->routing->eligibleAgents('payment_review')
                ->whereColumn('team.id', 'support_tasks.support_team_id')
                ->whereColumn('member.user_id', 'support_tasks.assigned_to_user_id')
                ->selectRaw('1')))
            ->orderBy('due_at')->orderBy('id');
        $actionable = $this->firstAssignable($unassigned);

        return [
            'outstanding_amounts' => (object) CurrencyTotals::sum($outstanding->toBase(), 'amount_total - amount_paid'),
            'unassigned_receivable_id' => $actionable?->id,
            'unassigned_receivable_reference' => $actionable?->reference,
        ];
    }

    private function firstAssignable(Builder $unassigned): ?PropertyPlatformReceivable
    {
        $teams = $this->routing->eligibleAgents('payment_review', true)
            ->distinct()->get(['team.id', 'team.governorate_id', 'team.is_fallback']);
        if ($teams->isEmpty()) return null;

        if ($teams->contains('id', $this->routing->fallbackTeamId())) {
            return $unassigned->first(['id', 'reference']);
        }

        $eligible = $teams->where('is_fallback', false)->whereNotNull('governorate_id')->keyBy('governorate_id');
        if ($eligible->isEmpty()) return null;

        return $unassigned->select(['id', 'reference', 'property_id'])->lazy(100)
            ->first(fn (PropertyPlatformReceivable $due) => $eligible->has($this->governorateId($due)));
    }

    public function workspace(User $actor, array $filters): ?array
    {
        if (!$this->isExecutive($actor)) return null;

        $outstanding = $this->outstanding(isset($filters['governorate_id']) ? (int) $filters['governorate_id'] : null)
            ->whereHas('financialTerm', function ($term) use ($filters): void {
                if (!empty($filters['transaction_type'])) {
                    $term->where('transaction_type', $filters['transaction_type']);
                }
                if (!empty($filters['advertiser_type'])) {
                    $term->where('advertiser_type', $filters['advertiser_type']);
                }
            });
        $rows = (clone $outstanding)->with('advertiser:id,name')->orderBy('due_at')->orderBy('id')->limit(250)->get();

        $tasks = SupportTask::query()->where('source_type', self::SOURCE_TYPE)
            ->whereIn('source_id', $rows->modelKeys())->with('assignee:id,name')->get()->keyBy('source_id');

        return [
            'outstanding_amounts' => (object) CurrencyTotals::sum($outstanding->toBase(), 'amount_total - amount_paid'),
            'confirmed_amounts' => (object) $this->confirmedAmounts($filters),
            'receivables' => $rows->map(fn ($row) => $this->receivableData($row, $tasks->get($row->id)))->values(),
        ];
    }

    private function confirmedAmounts(array $filters): array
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
        if (isset($filters['governorate_id'])) {
            $payments->join('properties as p', 'p.id', '=', 'pay.property_id')
                ->join('geo_cells as gc', 'gc.id', '=', 'p.geo_cell_id')
                ->where('gc.governorate_id', $filters['governorate_id']);
        }

        $period = $filters['period'] ?? '30d';
        if ($period !== 'all') {
            $today = Carbon::today('Asia/Aden');
            $from = (clone $today)->subDays(match ($period) { '7d' => 6, '30d' => 29, default => 0 });
            $payments->where('pay.confirmed_at', '>=', $from->utc())
                ->where('pay.confirmed_at', '<', $today->addDay()->utc());
        }

        return CurrencyTotals::sum($payments, 'pay.required_amount', 'pay.currency');
    }

    public function detail(User $actor, PropertyPlatformReceivable $receivable): array
    {
        $task = $this->task($receivable)->with('assignee:id,name')->first();
        $executive = $this->isExecutive($actor);
        $scopedManager = $task && $actor->hasPermission('payments.review')
            && in_array((int) $task->support_team_id, $this->routing->managedTeamIds($actor), true);
        $scopedAgent = $task && (int) $task->assigned_to_user_id === (int) $actor->id
            && $this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $actor->id)->exists();
        abort_unless($actor->isActive() && ($executive || $scopedManager || $scopedAgent), 403);

        $data = $this->receivableData($receivable, $task);
        $outstanding = $this->isOutstanding($receivable);
        $assigned = $task?->assigned_to_user_id
            && $this->eligibleAgents((int) $task->support_team_id)->where('member.user_id', $task->assigned_to_user_id)->exists();
        $candidates = [];
        if ($executive && $outstanding && !$assigned) {
            $teamId = $this->routing->teamId($this->governorateId($receivable), 'payment_review');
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
            'awaiting_review' => DB::table('property_payments')
                ->where('deal_financial_term_id', $receivable->deal_financial_term_id)
                ->where('mode', 'platform_receivable')
                ->whereIn('status', ['proof_submitted', 'under_review'])->exists(),
            'can_assign' => $executive && $outstanding && !$assigned && $candidates !== [],
            'assignment_unavailable' => $executive && $outstanding && !$assigned && $candidates === [],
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

            if (!$this->isOutstanding($due) || ($task && !$task->isActive())) {
                throw new ConflictHttpException('المستحق غير متاح للإسناد.');
            }

            $governorateId = $this->governorateId($due);
            $teamId = $this->routing->teamId($governorateId, 'payment_review');
            $employee = $this->eligibleAgents($teamId, true)->where('member.user_id', $employeeId)
                ->where('member.user_id', '<>', $actor->id)
                ->first(['staff_user.id', 'staff_user.name']);
            abort_unless($employee, 422, 'اختر موظفًا مخوّلًا في فريق متابعة المستحق.');

            $task ??= new SupportTask();
            $from = $task->status;
            $task->forceFill([
                'source_type' => self::SOURCE_TYPE,
                'source_id' => $due->id,
                'source_reference' => $due->reference,
                'subject' => 'متابعة مستحق '.$due->reference,
                'requester_user_id' => $due->advertiser_user_id,
                'requester_name_snapshot' => $due->advertiser?->name,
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

            $this->event($task, $actor, 'assigned', $from, ['from_user_id' => $formerEmployeeId, 'to_user_id' => $employee->id]);
            $this->audit->record($actor, 'finance.receivable_followup_assigned', $task, [
                'receivable_id' => $due->id,
                'to_user_id' => $employee->id,
            ], $request, $due->advertiser_user_id);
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
    }

    private function outstanding(?int $governorateId): Builder
    {
        return PropertyPlatformReceivable::query()->outstanding()->when($governorateId !== null,
            fn (Builder $query) => $query->whereIn('property_id', DB::table('properties as p')
                ->join('geo_cells as gc', 'gc.id', '=', 'p.geo_cell_id')
                ->where('gc.governorate_id', $governorateId)->select('p.id')));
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
        return [
            'id' => $receivable->id,
            'reference' => $receivable->reference,
            'debtor_name' => $receivable->advertiser?->name,
            'remaining_amount' => round(max(0, $receivable->amount_total - $receivable->amount_paid), 2),
            'currency' => $receivable->currency,
            'due_at' => $receivable->due_at?->toIso8601String(),
            'task_id' => $task?->id,
            'assignee_name' => $task?->assignee?->name ?? $task?->assigned_to_name_snapshot,
        ];
    }

    private function event(SupportTask $task, User $actor, string $action, ?string $from, array $metadata): void
    {
        SupportTaskEvent::query()->create([
            'support_task_id' => $task->id,
            'actor_user_id' => $actor->id,
            'actor_name_snapshot' => $actor->name,
            'event' => $action,
            'from_status' => $from,
            'to_status' => $task->status,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
