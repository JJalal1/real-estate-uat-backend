<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ModerationEnforcementPolicy;
use App\Models\SupportCaseEvent;
use App\Services\ContentModeration\EnforcementPolicy;
use App\Services\ContentModeration\PenaltySimulation;
use App\Services\ContentModeration\ViolationLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ModerationEnforcementController extends Controller
{
    public function __construct(private readonly EnforcementPolicy $enforcement) {}

    public function show(Request $request): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000']]);
        $policy = $this->enforcement->current();
        abort_if($policy === null, 503);
        $history = ModerationEnforcementPolicy::query()->where('revision', '<=', $policy->revision)
            ->orderByDesc('revision')->paginate(10, page: (int) ($input['page'] ?? 1));

        return response()->json(['data' => $this->status($policy) + [
            'reference_rules' => ['severities' => EnforcementPolicy::REFERENCE_SEVERITIES, 'actions' => EnforcementPolicy::REFERENCE_ACTIONS],
            'history' => $this->page($history, self::policyRow(...)),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $severities = PenaltySimulation::SEVERITIES;
        $actions = EnforcementPolicy::ACTIONS;
        $input = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:400'],
            'enabled' => ['required', 'boolean'],
            'rules' => ['required', 'array:severities,actions', 'required_array_keys:severities,actions'],
            'rules.severities' => ['required', 'array:'.implode(',', $severities), 'required_array_keys:'.implode(',', $severities)],
            'rules.severities.*' => ['required', 'array:points,valid_days'],
            'rules.severities.*.points' => ['required', 'integer', 'between:1,100'],
            'rules.severities.*.valid_days' => ['required', 'integer', 'between:1,3650'],
            'rules.actions' => ['required', 'array:'.implode(',', $actions), 'required_array_keys:'.implode(',', $actions)],
            'rules.actions.*' => ['required', 'array:enabled,threshold,duration_hours'],
            'rules.actions.*.enabled' => ['required', 'boolean'],
            'rules.actions.*.threshold' => ['required', 'integer', 'between:1,10000'],
            'rules.actions.*.duration_hours' => ['required', 'integer', 'between:0,8760'],
        ]);

        $rules = ['severities' => [], 'actions' => []];
        foreach ($severities as $severity) {
            $values = $input['rules']['severities'][$severity];
            $rules['severities'][$severity] = ['points' => (int) $values['points'], 'valid_days' => (int) $values['valid_days']];
        }
        foreach ($actions as $action) {
            $rule = $input['rules']['actions'][$action];
            $duration = (int) $rule['duration_hours'];
            if (($action === 'warning') !== ($duration === 0)) {
                throw ValidationException::withMessages([
                    'rules.actions.'.$action.'.duration_hours' => ['مدة التنبيه صفر، والإجراءات المؤقتة تحتاج مدة موجبة.'],
                ]);
            }
            $rules['actions'][$action] = [
                'enabled' => (bool) $rule['enabled'], 'threshold' => (int) $rule['threshold'], 'duration_hours' => $duration,
            ];
        }

        $version = $this->enforcement->update($request, (int) $input['expected_revision'], $rules, (bool) $input['enabled'], trim($input['reason']));

        return response()->json(['data' => $this->status($version)]);
    }

    public function emergency(Request $request): JsonResponse
    {
        $input = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'],
            'stopped' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:400'],
        ]);
        $version = $this->enforcement->emergency($request, (int) $input['expected_revision'], (bool) $input['stopped'], trim($input['reason']));

        return response()->json(['data' => $this->status($version)]);
    }

    public function violations(Request $request): JsonResponse
    {
        $input = $this->recordFilters($request);
        $query = DB::table('moderation_violations')->select([
            'id', 'user_id', 'content_type', 'source_type', 'severity', 'policy_version', 'catalog_revision', 'rules_version',
            'points', 'confirmed_at', 'expires_at', 'voided_at', 'enforcement_review_pending_at',
        ])->orderByDesc('id');
        if (isset($input['user_id'])) $query->where('user_id', $input['user_id']);
        $page = $query->paginate(20, page: (int) ($input['page'] ?? 1));
        $records = $this->page($page, static fn (object $row) => [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'content_type' => $row->content_type,
            'source_type' => $row->source_type, 'severity' => $row->severity,
            'policy_version' => $row->policy_version, 'catalog_revision' => $row->catalog_revision === null ? null : (int) $row->catalog_revision,
            'rules_version' => $row->rules_version === null ? null : (int) $row->rules_version, 'points' => (int) $row->points,
            'confirmed_at' => self::date($row->confirmed_at), 'expires_at' => self::date($row->expires_at),
            'enforcement_review_pending' => $row->enforcement_review_pending_at !== null && $row->voided_at === null,
            'state' => match (true) {
                $row->voided_at !== null => 'reversed',
                $row->expires_at !== null && CarbonImmutable::parse($row->expires_at)->lte(now()) => 'expired',
                default => 'confirmed',
            },
        ]);
        if (isset($input['user_id'])) {
            $records['behavior'] = app(ViolationLedger::class)->behaviorFor((int) $input['user_id']);
        }
        return response()->json(['data' => $records]);
    }

    public function sanctions(Request $request): JsonResponse
    {
        $input = $this->recordFilters($request);
        $query = DB::table('moderation_enforcement_sanctions')->select([
            'id', 'user_id', 'violation_id', 'policy_revision', 'action', 'threshold', 'started_at', 'expires_at', 'ended_at', 'end_reason',
        ])->orderByDesc('id');
        if (isset($input['user_id'])) $query->where('user_id', $input['user_id']);
        $page = $query->paginate(20, page: (int) ($input['page'] ?? 1));
        return response()->json(['data' => $this->page($page, static fn (object $row) => [
            'id' => (int) $row->id, 'user_id' => (int) $row->user_id, 'violation_id' => (int) $row->violation_id,
            'policy_revision' => (int) $row->policy_revision, 'action' => $row->action, 'threshold' => (int) $row->threshold,
            'started_at' => self::date($row->started_at), 'expires_at' => self::date($row->expires_at),
            'ended_at' => self::date($row->ended_at), 'end_reason' => $row->end_reason,
            'state' => match (true) {
                $row->ended_at !== null => 'ended',
                $row->action === 'warning' => 'delivered',
                $row->expires_at !== null && CarbonImmutable::parse($row->expires_at)->lte(now()) => 'expired',
                default => 'active',
            },
        ])]);
    }

    public function appeals(Request $request): JsonResponse
    {
        $input = $this->recordFilters($request);
        $query = DB::table('support_cases as appeal')
            ->join('moderation_enforcement_sanctions as sanction', 'sanction.support_moderation_action_id', '=', 'appeal.target_id')
            ->where('appeal.target_type', 'moderation_appeal')
            ->select(['appeal.id', 'appeal.reference', 'appeal.status', 'appeal.created_at', 'appeal.resolved_at',
                'sanction.id as sanction_id', 'sanction.user_id', 'sanction.action'])
            ->orderByDesc('appeal.id');
        if (isset($input['user_id'])) $query->where('sanction.user_id', $input['user_id']);
        $page = $query->paginate(20, page: (int) ($input['page'] ?? 1));
        $outcomes = SupportCaseEvent::query()->whereIn('support_case_id', $page->getCollection()->pluck('id'))
            ->where('event', 'moderation_appeal_decided')->orderBy('id')->get(['support_case_id', 'metadata'])
            ->mapWithKeys(static fn (SupportCaseEvent $event) => [$event->support_case_id => $event->metadata['decision'] ?? null]);

        return response()->json(['data' => $this->page($page, static fn (object $row) => [
            'id' => (int) $row->id, 'sanction_id' => (int) $row->sanction_id, 'user_id' => (int) $row->user_id,
            'reference' => $row->reference, 'status' => $row->status, 'action' => $row->action,
            'outcome' => $outcomes[$row->id] ?? null,
            'created_at' => self::date($row->created_at), 'resolved_at' => self::date($row->resolved_at),
        ])]);
    }

    private function status(ModerationEnforcementPolicy $policy): array
    {
        return [
            'policy' => self::policyRow($policy),
            'hard_enabled' => (bool) config('content_moderation.enforcement_enabled', false),
            'armed' => $this->enforcement->armed($policy),
            'mode' => config('content_moderation.enforcement_mode', 'isolated'),
        ];
    }

    private static function policyRow(ModerationEnforcementPolicy $version): array
    {
        return $version->only(['revision', 'rules_revision', 'rules', 'enabled', 'emergency_stopped', 'actor_user_id', 'change_kind', 'reason'])
            + ['created_at' => $version->created_at->toIso8601String()];
    }

    private function recordFilters(Request $request): array
    {
        return $request->validate(['page' => ['sometimes', 'integer', 'between:1,10000'], 'user_id' => ['sometimes', 'integer', 'min:1']]);
    }

    private function page(LengthAwarePaginator $page, callable $present): array
    {
        return [
            'items' => array_map($present, $page->items()), 'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(), 'total' => $page->total(),
        ];
    }

    private static function date(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }
}
