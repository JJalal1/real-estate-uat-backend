<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\SupportTask;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\ArabicListingNumber;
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

    private const ADMIN_ACTIVITY = [
        'access.roles_changed',
        'access.permission_overrides_changed',
        'account.status_changed',
        'account.verification_approved',
        'account.verification_more_info_requested',
        'account.verification_rejected',
        'broker.account_verification_approved',
        'broker.account_verification_rejected',
        'admin.account_restriction_applied',
        'admin.account_restriction_lifted',
        'support.report_group_decision',
        'support.publication_restored',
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
        $province = $market->canonicalGovernorateId($filters['governorate_id'] ?? null);
        [$start, $end] = $this->dates($period);
        $result = $statistics->forExecutive($request->user(), $start->toDateString(), $end->toDateString(), $province);
        $result['decisions'] = $this->pendingDecisions($province)->count();
        $result['unread_messages'] = UserNotification::query()->where('user_id', $request->user()->id)
            ->where('entity_type', 'support_staff_thread')->whereNull('read_at')->count();
        $result['governorates'] = $market->governorates();
        $result['market_report'] = $market->reports($start->utc(), $end->addDay()->utc(), $province);
        $result['finance_follow_up'] = $finance->overview($province, $period);
        if (config('manager_assistant.enabled')) $result['assistant_available'] = true;
        $result['journey'] = [];
        foreach (array_keys(self::JOURNEY) as $metric) {
            $result['journey'][$metric] = $this->journey($metric, $start, $end, $province, $statistics)->count();
        }

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function market(Request $request, ExecutiveMarketStatistics $statistics): JsonResponse
    {
        $this->authorizeExecutive($request);
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['day', '7d', '30d'])],
            'governorate_id' => ['nullable', 'integer', 'exists:governorates,id'],
        ]);
        $period = $filters['period'] ?? '7d';
        $province = $statistics->canonicalGovernorateId($filters['governorate_id'] ?? null);
        [$start, $end] = $this->dates($period);
        $result = $statistics->market($start->utc(), $end->addDay()->utc(), $province);
        $result['governorates'] = $statistics->governorates();
        $result['period'] = $period;
        $result['governorate_id'] = $province;

        return response()->json(['data' => $result])->header('Cache-Control', 'private, no-store');
    }

    public function activity(Request $request): JsonResponse
    {
        $this->authorizeExecutive($request);
        abort_unless($request->user()->hasPermission('audit.view'), 403);

        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['day', '7d', '30d', 'all'])],
            'action' => ['nullable', 'string', 'max:120'],
            'actor_user_id' => ['nullable', 'integer', 'min:1'],
            'target_user_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $query = AuditLog::query()->withoutErasedStaff()->whereIn('action', self::ADMIN_ACTIVITY);
        foreach (['action', 'actor_user_id', 'target_user_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (isset($filters['period']) && $filters['period'] !== 'all') {
            [$start, $end] = $this->dates($filters['period']);
            $query->where('created_at', '>=', $start->utc())->where('created_at', '<', $end->addDay()->utc());
        }

        $page = $query->latest('created_at')->latest('id')->paginate($filters['per_page'] ?? 15);
        $logs = $page->getCollection();
        $targetNames = User::query()->whereIn('id', $logs->pluck('target_user_id')->filter()->unique())
            ->where('account_status', '<>', User::STATUS_DELETED)->pluck('name', 'id');

        return response()->json([
            'data' => $logs->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'actor' => $log->actor_name_snapshot,
                'actor_user_id' => $log->actor_user_id,
                'target_user_id' => $log->target_user_id,
                'target_name' => $targetNames->get($log->target_user_id),
                'subject_type' => $log->subject_type,
                'subject_id' => $log->subject_id,
                'day_in_yemen' => $log->created_at?->copy()->setTimezone('Asia/Aden')->format('Y-m-d H:i'),
                'created_at' => $log->created_at?->toIso8601String(),
                'before' => $log->metadata['before'] ?? null,
                'after' => $log->metadata['after'] ?? null,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function records(Request $request, SupportTeamStatistics $statistics, ExecutiveMarketStatistics $market): JsonResponse
    {
        $this->authorizeExecutive($request);
        $filters = $request->validate([
            'metric' => ['required', Rule::in(['received','completed','overdue','escalated','published','all_properties',
                'market_properties','offices','verifications', ...array_keys(self::JOURNEY)])],
            'period' => ['nullable', Rule::in(['day','7d','30d'])],
            'governorate_id' => ['nullable','integer','exists:governorates,id'],
            'type' => ['nullable','string','max:40'],
            'search' => ['nullable', 'string', 'max:120'],
            'state' => ['nullable', Rule::in(['pending', 'needs_more_info'])],
            'page' => ['nullable','integer','min:1'],
        ]);
        $metric = $filters['metric'];
        $province = $market->canonicalGovernorateId($filters['governorate_id'] ?? null);
        [$start, $end] = $this->dates($filters['period'] ?? 'day');
        $from = $start->utc();
        $until = $end->addDay()->utc();
        if (isset(self::JOURNEY[$metric])) {
            $query = $this->journey($metric, $start, $end, $province, $statistics)->select('id','created_at as happened_at');
        } elseif (in_array($metric, ['published','all_properties','market_properties'], true)) {
            $properties = $province === null ? Property::query() : $statistics->provinceProperties([$province]);
            if ($metric === 'published') $properties->where('published_at','>=',$from)->where('published_at','<',$until);
            if ($metric === 'market_properties') $properties->publiclyVisible();
            $query = $properties->when(isset($filters['type']), fn ($q) => $q->where('type',$filters['type']))
                ->select('id','title','published_at as happened_at', 'availability_status as state');
        } elseif (in_array($metric, ['offices','verifications'], true)) {
            $query = DB::table('account_verification_profiles as vp')->join('users as u','u.id','=','vp.user_id')
                ->where('u.account_status', '<>', User::STATUS_DELETED)
                ->when($metric === 'offices', fn ($q) => $q->where('vp.type','office')->where('vp.status','approved'),
                    fn ($q) => $q->whereIn('vp.type',['broker','office'])->whereIn('vp.status',['pending','needs_more_info'])
                        ->when(isset($filters['state']), fn ($q) => $q->where('vp.status', $filters['state'])))
                ->when(isset($filters['type']), fn ($q) => $q->where('vp.type', $filters['type']));
            $officeName = $query->getGrammar()->wrap('vp.details->office_name');
            $search = trim($filters['search'] ?? '');
            if ($search !== '') {
                $digits = preg_match('/\A[0-9٠-٩۰-۹]+\z/u', $search) ? ArabicListingNumber::normalize($search) : '';
                $id = filter_var(ltrim($digits, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $name = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $query->where(fn ($identity) => $identity->whereRaw("u.name LIKE ? ESCAPE '!'", [$name])
                    ->orWhere(fn ($office) => $office->where('vp.type', 'office')->whereRaw("$officeName LIKE ? ESCAPE '!'", [$name]))
                    ->when($id !== false, fn ($q) => $q->orWhere('vp.id', $id)));
            }
            if ($province !== null) {
                $market->filterVerificationGovernorate($query, $province);
            }
            $query->select('vp.id as id','vp.updated_at as happened_at','vp.status as state','vp.type')
                ->selectRaw("CASE WHEN vp.type = 'office' THEN COALESCE(NULLIF($officeName, ''), u.name) ELSE u.name END AS title");
        } else {
            $tasks = SupportTask::query()->when($province !== null, fn ($query) => $query->where('governorate_id', $province))
                ->whereNotIn('source_type',['contact_followup','account_verification','report_contact']);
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
            return ['id'=>(int)$row->id,'title'=>$row->title ?? null,'state'=>$row->state ?? null,'type'=>$row->type ?? null,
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
