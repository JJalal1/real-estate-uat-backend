<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\SupportTask;
use App\Models\UserNotification;
use App\Services\ExecutiveMarketStatistics;
use App\Services\ReceivableFollowUpService;
use App\Services\SupportTaskService;
use App\Services\SupportTeamStatistics;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class GeneralManagerOperationsController extends Controller
{
    private const JOURNEY = [
        'conversations' => ['message_threads', 'property_id'],
        'viewings' => ['viewing_bookings', 'target_id'],
        'agreements' => ['property_agreements', 'property_id'],
        'rental_contracts' => ['rental_contracts', 'property_id'],
    ];

    private function dates(string $period): array
    {
        $end = CarbonImmutable::now('Asia/Aden')->startOfDay();
        return [$end->subDays(match ($period) { '7d' => 6, '30d' => 29, default => 0 }), $end];
    }

    private function journey(string $metric, $start, $end, ?int $province, SupportTeamStatistics $statistics): \Illuminate\Database\Query\Builder
    {
        [$table, $propertyKey] = self::JOURNEY[$metric];
        $query = DB::table($table)->where('created_at', '>=', $start->utc())->where('created_at', '<', $end->addDay()->utc());
        if ($province !== null) {
            if ($metric === 'viewings') $query->where('target_type', 'property');
            $query->whereIn($propertyKey, $statistics->provinceProperties([$province])->select('id'));
        }
        return $query;
    }

    public function overview(
        Request $request,
        SupportTeamStatistics $statistics,
        ExecutiveMarketStatistics $market,
        ReceivableFollowUpService $finance,
    ): JsonResponse
    {
        $this->authorizeExecutive($request);
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['day', '7d', '30d'])],
            'governorate_id' => ['nullable', 'integer', 'exists:governorates,id'],
        ]);
        $period = $filters['period'] ?? 'day';
        $province = isset($filters['governorate_id']) ? (int) $filters['governorate_id'] : null;
        [$start, $end] = $this->dates($period);
        $result = $statistics->forExecutive($request->user(), $start->toDateString(), $end->toDateString(), $province);
        $result['decisions'] = $this->pendingDecisions($province)->count();
        $result['unread_messages'] = UserNotification::query()->where('user_id', $request->user()->id)
            ->where('entity_type', 'support_staff_thread')->whereNull('read_at')->count();
        $result['governorates'] = $market->governorates();
        $result['market_report'] = $market->reports($start->utc(), $end->addDay()->utc(), $province);
        $result['finance_follow_up'] = $finance->overview($province);
        $result['journey'] = [];
        foreach (array_keys(self::JOURNEY) as $metric) {
            $result['journey'][$metric] = $this->journey($metric, $start, $end, $province, $statistics)->count();
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function market(Request $request, ExecutiveMarketStatistics $statistics): JsonResponse
    {
        $this->authorizeExecutive($request);

        return response()->json(['data' => $statistics->market()])->header('Cache-Control', 'private, no-store');
    }

    public function activity(Request $request): JsonResponse
    {
        $this->authorizeExecutive($request);
        abort_unless($request->user()->hasPermission('audit.view'), 403);

        $rows = AuditLog::query()->where(fn ($actions) => $actions
            ->whereIn('action', ['support_team.saved', 'support_team.delegation_updated',
                'access.roles_changed', 'access.permission_overrides_changed', 'finance.payment_method_updated'])
            ->orWhere(fn ($payment) => $payment->where('action', 'finance.payment_reviewed')
                ->where('metadata->status', 'confirmed')))
            ->latest('id')->limit(15)->get();

        return response()->json(['data' => $rows->map(fn (AuditLog $log) => [
            'id' => $log->id,
            'action' => $log->action,
            'actor' => $log->actor_name_snapshot,
            'manager_appointed' => $log->action === 'support_team.delegation_updated'
                && ($log->metadata['manager'] ?? false)
                && (int) ($log->metadata['previous_manager_id'] ?? 0) !== (int) $log->target_user_id,
            'day_in_yemen' => $log->created_at?->copy()->setTimezone('Asia/Aden')->format('Y-m-d H:i'),
        ])])->header('Cache-Control', 'private, no-store');
    }

    public function records(Request $request, SupportTeamStatistics $statistics): JsonResponse
    {
        $this->authorizeExecutive($request);
        $filters = $request->validate([
            'metric' => ['required', Rule::in(['received','completed','overdue','escalated','published','all_properties',
                'market_properties','offices','verifications', ...array_keys(self::JOURNEY)])],
            'period' => ['nullable', Rule::in(['day','7d','30d'])],
            'team_id' => ['nullable','integer','exists:support_teams,id'],
            'governorate_id' => ['nullable','integer','exists:governorates,id'],
            'type' => ['nullable','string','max:40'],
            'page' => ['nullable','integer','min:1'],
        ]);
        $metric = $filters['metric'];
        $province = isset($filters['governorate_id']) ? (int)$filters['governorate_id'] : null;
        [$start, $end] = $this->dates($filters['period'] ?? 'day');
        $teams = DB::table('support_teams')->where('is_active', true)
            ->when($province, fn ($q) => $q->where('governorate_id', $province))
            ->when(isset($filters['team_id']), fn ($q) => $q->where('id', $filters['team_id']));
        $from = $start->utc();
        $until = $end->addDay()->utc();
        if (isset(self::JOURNEY[$metric])) {
            $query = $this->journey($metric, $start, $end, $province, $statistics)->select('id','created_at as happened_at');
        } elseif (in_array($metric, ['published','all_properties','market_properties'], true)) {
            $properties = match (true) {
                isset($filters['team_id']), $metric === 'published' && $province === null =>
                    $statistics->provinceProperties((clone $teams)->whereNotNull('governorate_id')->pluck('governorate_id')->all()),
                $province !== null => $statistics->provinceProperties([$province]),
                default => Property::query(),
            };
            if ($metric === 'published') $properties->where('published_at','>=',$from)->where('published_at','<',$until);
            if ($metric === 'market_properties') $properties->publiclyVisible();
            $query = $properties->when(isset($filters['type']), fn ($q) => $q->where('type',$filters['type']))
                ->select('id','title','published_at as happened_at', 'availability_status as state');
        } elseif (in_array($metric, ['offices','verifications'], true)) {
            $query = DB::table('account_verification_profiles as vp')->join('users as u','u.id','=','vp.user_id')
                ->when($metric === 'offices', fn ($q) => $q->where('vp.type','office')->where('vp.status','approved'),
                    fn ($q) => $q->whereIn('vp.type',['broker','office'])->whereIn('vp.status',['pending','needs_more_info']))
                ->select('vp.id as id','u.name as title','vp.updated_at as happened_at','vp.status as state');
        } else {
            $tasks = SupportTask::query()->whereIn('support_team_id', (clone $teams)->select('id'))
                ->whereNotIn('source_type',['contact_followup','account_verification']);
            $query = match ($metric) {
                'received' => $tasks->where('created_at','>=',$from)->where('created_at','<',$until),
                'completed' => $tasks->whereIn('status',SupportTaskService::CLOSED_STATUSES)->where('completed_at','>=',$from)->where('completed_at','<',$until),
                'overdue' => $tasks->whereIn('status',SupportTaskService::ACTIVE_STATUSES)->where('sla_due_at','<=',now()),
                'escalated' => $tasks->whereIn('id', DB::table('support_task_events')->select('support_task_id')
                    ->whereIn('event',['escalated','escalated_to_executive'])->where('created_at','>=',$from)->where('created_at','<',$until)),
            };
            $query->select('id','subject as title','status as state','last_activity_at as happened_at');
        }
        $page = $query->orderByDesc('happened_at')->orderByDesc('id')->paginate(25);
        $rows = $page->getCollection()->map(function ($row): array {
            return ['id'=>(int)$row->id,'title'=>$row->title ?? null,'state'=>$row->state ?? null,
                'day_in_yemen'=>$row->happened_at ? CarbonImmutable::parse($row->happened_at,'UTC')->setTimezone('Asia/Aden')->toDateString() : null];
        });
        return response()->json(['data'=>$rows, 'meta'=>['current_page'=>$page->currentPage(),
            'last_page'=>$page->lastPage(),'total'=>$page->total()]])->header('Cache-Control', 'private, no-store');
    }

    public function decision(Request $request, SupportTask $task, SupportTaskService $tasks): JsonResponse
    {
        $this->authorizeExecutive($request);
        abort_if($task->source_type === 'contact_followup', 404);

        return response()->json(['data' => $tasks->taskData($task, $request->user())]);
    }

    public function resolve(Request $request, SupportTask $task, SupportTaskService $tasks): JsonResponse
    {
        $this->authorizeExecutive($request);
        $input = $request->validate(['note' => ['required', 'string', 'min:3', 'max:1200']]);
        $task = $tasks->resolveEscalation($request->user(), $task, trim($input['note']), $request, executiveOnly: true);

        return response()->json(['data' => $tasks->taskData($task, $request->user())]);
    }

    public function decisions(Request $request, SupportTaskService $tasks): JsonResponse
    {
        $this->authorizeExecutive($request);
        $filters = $request->validate(['governorate_id' => ['nullable', 'integer', 'exists:governorates,id']]);
        $province = isset($filters['governorate_id']) ? (int) $filters['governorate_id'] : null;
        $page = $this->pendingDecisions($province)->with(['team:id,name_ar', 'governorate:id,name_ar'])
            ->latest('escalated_at')->latest('id')->paginate(25);

        return response()->json([
            'data' => collect($page->items())->map(fn (SupportTask $task) => $tasks->taskData($task, $request->user())),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    private function pendingDecisions(?int $province): Builder
    {
        return SupportTask::query()->where('status', 'escalated')->whereNotNull('metadata->executive_escalation')
            ->when($province, fn ($query) => $query->where('governorate_id', $province));
    }

    private function authorizeExecutive(Request $request): void
    {
        $actor = $request->user();
        abort_unless($actor?->isActive() && ($actor->is_platform_owner || $actor->hasRole('super_admin')), 403);
    }
}
