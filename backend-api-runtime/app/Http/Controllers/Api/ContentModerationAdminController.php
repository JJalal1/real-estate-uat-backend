<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentModerationCatalog;
use App\Models\ContentModerationEvent;
use App\Models\ContentModerationReviewDecision;
use App\Models\ContentModerationRule;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\ContentModeration\CatalogDefaults;
use App\Services\ContentModeration\ContentModerationService;
use App\Services\ContentModeration\ContentModerationEngine;
use App\Services\ContentModeration\ModerationCatalog;
use App\Services\ContentModeration\ViolationLedger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContentModerationAdminController extends Controller
{
    public function __construct(private readonly ModerationCatalog $catalog, private readonly AuditLogService $audit) {}

    public function workspace(Request $request): JsonResponse
    {
        $snapshot = $this->catalog->snapshot();
        $surfaces = [];
        foreach (CatalogDefaults::LABELS as $key => $label) $surfaces[] = [
            'key' => $key, 'label' => $label, 'enabled' => (bool) ($snapshot['surfaces'][$key] ?? false),
            'allowed_fields' => ContentModerationService::SURFACES[$key], 'public' => $key !== 'private_message',
        ];
        $categories = [];
        foreach (CatalogDefaults::CATEGORIES as $key => $label) $categories[] = compact('key', 'label');
        $policies = [];
        foreach ($snapshot['policies'] as $surface => $items) foreach ($items as $category => $action) $policies[] = compact('category', 'surface', 'action');
        return response()->json(['data' => [
            'revision' => $snapshot['revision'], 'hard_enabled' => (bool) config('content_moderation.enabled', false),
            'capabilities' => ['can_read' => true, 'can_manage' => $request->user()->hasPermission('settings.manage'),
                'can_review' => true, 'can_simulate_penalties' => $request->user()->hasPermission('settings.manage'),
                'can_manage_enforcement' => $request->user()->hasPermission('settings.manage')],
            'category_catalog_editable' => false, 'surfaces' => $surfaces, 'categories' => $categories,
            'policies' => $policies, 'languages' => CatalogDefaults::LANGUAGES, 'actions' => CatalogDefaults::ACTIONS,
            'counts' => [
                'rules' => ContentModerationRule::query()->whereNull('archived_at')->where('kind', '!=', 'exception')->count(),
                'exceptions' => ContentModerationRule::query()->whereNull('archived_at')->where('kind', 'exception')->count(),
                'pending_review' => ContentModerationEvent::query()->where('is_private', false)->where('status', 'pending')->count(),
            ],
        ]]);
    }

    public function rules(Request $request): JsonResponse
    {
        $values = $request->validate([
            'kind' => ['sometimes', Rule::in(['literal', 'regex', 'exception'])],
            'category' => ['sometimes', Rule::in(array_keys(CatalogDefaults::CATEGORIES))],
            'language' => ['sometimes', Rule::in(CatalogDefaults::LANGUAGES)],
            'enabled' => ['sometimes', 'boolean'], 'archived' => ['sometimes', 'boolean'],
            'q' => ['sometimes', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = ContentModerationRule::query();
        foreach (['kind', 'category', 'language', 'enabled'] as $field) if (array_key_exists($field, $values)) $query->where($field, $values[$field]);
        $request->boolean('archived') ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        if (isset($values['q'])) $query->where('pattern', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $values['q']).'%');
        [$page, $revision] = DB::transaction(function () use ($query, $values): array {
            $catalog = ContentModerationCatalog::query()->whereKey(1)->sharedLock()->firstOrFail();
            return [$query->orderBy('id')->paginate($values['per_page'] ?? 50), $catalog->revision];
        });
        return response()->json(['data' => $page->getCollection()->map(fn ($rule) => $this->ruleDto($rule)),
            'meta' => ['revision' => $revision, 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function rule(Request $request, int $rule): JsonResponse
    {
        $data = DB::transaction(function () use ($rule): array {
            $catalog = ContentModerationCatalog::query()->whereKey(1)->sharedLock()->firstOrFail();
            return ['rule' => $this->ruleDto(ContentModerationRule::query()->findOrFail($rule)), 'revision' => $catalog->revision];
        });
        return response()->json(['data' => $data]);
    }

    public function createRule(Request $request): JsonResponse
    {
        $this->manage($request); $values = $this->ruleValues($request, false);
        $result = $this->mutate($request, $values['expected_revision'], function () use ($values): array {
            $rule = ContentModerationRule::query()->create(['key' => 'custom_'.strtolower(Str::random(24)),
                ...array_intersect_key($values, array_flip(['kind', 'category', 'pattern', 'language', 'surfaces', 'enabled', 'evasion']))]);
            return ['rule' => $rule];
        }, 'rule.created');
        return response()->json(['data' => ['revision' => $result['revision'], 'rule' => $this->ruleDto($result['rule'])]], 201);
    }

    public function updateRule(Request $request, int $rule): JsonResponse
    {
        $this->manage($request); $values = $this->ruleValues($request, true);
        $result = $this->mutate($request, $values['expected_revision'], function () use ($values, $rule): array {
            $current = ContentModerationRule::query()->findOrFail($rule);
            abort_if($current->archived_at !== null, 409, 'لا يمكن تعديل قاعدة مؤرشفة.');
            $current->fill(array_intersect_key($values, array_flip(['kind', 'category', 'pattern', 'language', 'surfaces', 'enabled', 'evasion'])))->save();
            return ['rule' => $current];
        }, 'rule.updated');
        return response()->json(['data' => ['revision' => $result['revision'], 'rule' => $this->ruleDto($result['rule'])]]);
    }

    public function archiveRule(Request $request, int $rule): JsonResponse
    {
        $this->manage($request); $values = $request->validate(['expected_revision' => ['required', 'integer', 'min:1']]);
        $result = $this->mutate($request, $values['expected_revision'], function () use ($rule): array {
            $current = ContentModerationRule::query()->findOrFail($rule);
            $current->forceFill(['enabled' => false, 'archived_at' => now()])->save();
            return ['rule' => $current];
        }, 'rule.archived');
        return response()->json(['data' => ['revision' => $result['revision'], 'rule' => $this->ruleDto($result['rule'])]]);
    }

    public function updateSurface(Request $request, string $surface): JsonResponse
    {
        $this->manage($request); abort_unless(isset(CatalogDefaults::LABELS[$surface]), 404);
        $values = $request->validate(['expected_revision' => ['required', 'integer', 'min:1'], 'enabled' => ['required', 'boolean']]);
        $result = $this->mutate($request, $values['expected_revision'], function ($catalog) use ($surface, $values): array {
            $surfaces = $catalog->surfaces; $surfaces[$surface] = $values['enabled']; $catalog->surfaces = $surfaces;
            return [];
        }, 'surface.updated');
        return response()->json(['data' => ['revision' => $result['revision']]]);
    }

    public function updatePolicies(Request $request): JsonResponse
    {
        $this->manage($request);
        $values = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'], 'policies' => ['required', 'array', 'min:1', 'max:42'],
            'policies.*' => ['required', 'array:category,surface,action'],
            'policies.*.category' => ['required', Rule::in(array_keys(CatalogDefaults::CATEGORIES))],
            'policies.*.surface' => ['required', Rule::in(array_keys(CatalogDefaults::LABELS))],
            'policies.*.action' => ['required', Rule::in(CatalogDefaults::ACTIONS)],
        ]);
        $keys = array_map(fn ($p) => $p['surface'].':'.$p['category'], $values['policies']);
        if (count(array_unique($keys)) !== count($keys)) throw ValidationException::withMessages(['policies' => ['تكررت سياسة التصنيف في الموضع نفسه.']]);
        $result = $this->mutate($request, $values['expected_revision'], function ($catalog) use ($values): array {
            $policies = $catalog->policies;
            foreach ($values['policies'] as $policy) $policies[$policy['surface']][$policy['category']] = $policy['action'];
            $catalog->policies = $policies; return [];
        }, 'policies.updated');
        return response()->json(['data' => ['revision' => $result['revision']]]);
    }

    public function events(Request $request): JsonResponse
    {
        $values = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected', 'applied', 'blocked'])],
            'surface' => ['sometimes', Rule::in(array_diff(array_keys(CatalogDefaults::LABELS), ['private_message']))],
            'action' => ['sometimes', Rule::in(CatalogDefaults::ACTIONS)],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        // Do not even fetch encrypted candidate bodies for a list/history request.
        $query = ContentModerationEvent::query()->where('is_private', false)->select($this->eventColumns());
        foreach (['status', 'surface', 'action'] as $field) if (isset($values[$field])) $query->where($field, $values[$field]);
        $page = $query->orderByDesc('id')->paginate($values['per_page'] ?? 30);
        return response()->json(['data' => $page->getCollection()->map(fn ($event) => $this->eventDto($event, $request)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()]]);
    }

    public function event(Request $request, int $event): JsonResponse
    {
        $current = ContentModerationEvent::query()->where('is_private', false)->findOrFail($event);
        $data = $this->eventDto($current, $request);
        $data['subject'] = ['type' => $current->subject_type, 'id' => $current->subject_id];
        $data['pending_fields'] = in_array($current->status, ['pending', 'approved'], true) ? $this->safePendingFields($current) : [];
        $data['preview_redacted'] = in_array('personal_data', $current->categories ?? [], true);
        $data['decisions'] = $current->decisions()->orderBy('id')->get()->map(fn ($decision) => [
            'id' => $decision->id, 'decision' => $decision->decision, 'reason' => $decision->reason,
            'reviewer_id' => $decision->reviewer_id, 'created_at' => $decision->created_at?->toIso8601String(),
        ])->all();
        // Reading held public content is auditable, but the content itself is never a log field.
        $this->audit->record($request->user(), 'content_moderation.review.opened', $current, [
            'event_id' => $current->id, 'revision' => $current->revision, 'visible_candidate' => $data['pending_fields'] !== [],
        ], $request);
        return response()->json(['data' => $data]);
    }

    public function decide(Request $request, int $event): JsonResponse
    {
        $values = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'], 'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['required', Rule::in(['false_positive', 'context_allowed', 'policy_violation', 'insufficient_context'])],
            'severity' => ['sometimes', Rule::in(ViolationLedger::SEVERITIES)],
        ]);
        $allowed = $values['decision'] === 'approve' ? ['false_positive', 'context_allowed'] : ['policy_violation', 'insufficient_context'];
        if (!in_array($values['reason'], $allowed, true)) throw ValidationException::withMessages(['reason' => ['اختر سببًا متوافقًا مع القرار.']]);
        $current = DB::transaction(function () use ($request, $event, $values) {
            $observed = ContentModerationEvent::query()->where('is_private', false)->findOrFail($event, ['actor_user_id']);
            $owner = $observed->actor_user_id ? User::query()->lockForUpdate()->find($observed->actor_user_id) : null;
            $current = ContentModerationEvent::query()->where('is_private', false)->lockForUpdate()->findOrFail($event);
            if ($current->revision !== (int) $values['expected_revision']) $this->conflict($current->revision, 'moderation_event_revision_conflict');
            abort_if($current->status !== 'pending', 409, 'سبق اتخاذ قرار بشأن هذا الطلب.');
            abort_if($current->actor_user_id === $request->user()->id, 403, 'لا يمكنك مراجعة المحتوى الذي أرسلته بنفسك.');
            if ($values['decision'] === 'approve' && $current->catalog_revision !== $this->revision()) {
                $this->conflict($this->revision(), 'moderation_catalog_changed');
            }
            app(\App\Services\ContentModeration\ContentModerationTargetService::class)->apply($current, $values['decision'], $request->user());
            $current->forceFill(['status' => $values['decision'] === 'approve' ? 'approved' : 'rejected',
                'human_decision' => $values['decision'], 'revision' => $current->revision + 1, 'resolved_at' => now(),
                'pending_fields' => $values['decision'] === 'approve' ? $current->pending_fields : null])->save();
            $decision = ContentModerationReviewDecision::query()->create(['event_id' => $current->id, 'reviewer_id' => $request->user()->id,
                'decision' => $values['decision'], 'reason' => $values['reason'], 'event_revision' => $current->revision, 'created_at' => now()]);
            if ($owner && $owner->account_status !== User::STATUS_DELETED) {
                app(ViolationLedger::class)->recordPublicReview($current, $decision, $values['severity'] ?? 'minor');
            }
            $this->audit->record($request->user(), 'content_moderation.review.decided', $current,
                ['event_id' => $current->id, 'decision' => $values['decision'], 'reason' => $values['reason'], 'revision' => $current->revision], $request);
            return $current;
        }, 3);
        return response()->json(['data' => $this->eventDto($current, $request)]);
    }

    public function statistics(Request $request): JsonResponse
    {
        $values = $request->validate(['since' => ['sometimes', 'date_format:Y-m-d'], 'until' => ['sometimes', 'date_format:Y-m-d']]);
        $until = isset($values['until']) ? CarbonImmutable::parse($values['until'], 'Asia/Aden')->endOfDay() : CarbonImmutable::now('Asia/Aden')->endOfDay();
        $since = isset($values['since']) ? CarbonImmutable::parse($values['since'], 'Asia/Aden')->startOfDay() : $until->subDays(29)->startOfDay();
        if ($since > $until || $since->diffInDays($until) > 366) throw ValidationException::withMessages(['since' => ['اختر مدة صحيحة لا تتجاوز 366 يومًا.']]);
        $base = ContentModerationEvent::query()->whereBetween('created_at', [$since->utc(), $until->utc()]);
        $group = fn ($query, $column) => $query->select($column)->selectRaw('COUNT(*) AS count')->groupBy($column)->orderBy($column)->get()
            ->map(fn ($row) => [$column => $row->$column, 'count' => (int) $row->count])->all();
        // Only content-free category arrays are streamed; private payloads do not exist.
        $categoryCounts = array_fill_keys(array_keys(CatalogDefaults::CATEGORIES), 0);
        foreach ((clone $base)->select(['id', 'categories'])->lazyById(500) as $row) {
            foreach (array_unique($row->categories ?? []) as $category) if (isset($categoryCounts[$category])) $categoryCounts[$category]++;
        }
        $byCategory = [];
        foreach ($categoryCounts as $category => $count) $byCategory[] = compact('category', 'count');
        $review = [];
        foreach (['pending', 'approved', 'rejected'] as $status) $review[$status] = (clone $base)->where('is_private', false)->where('status', $status)->count();
        return response()->json(['data' => [
            'period' => ['since' => $since->toDateString(), 'until' => $until->toDateString(), 'timezone' => 'Asia/Aden'],
            'total' => (clone $base)->count(), 'by_action' => $group(clone $base, 'action'), 'by_surface' => $group(clone $base, 'surface'),
            'by_category' => $byCategory, 'review' => $review,
            'private' => ['total' => (clone $base)->where('is_private', true)->count(), 'by_action' => $group((clone $base)->where('is_private', true), 'action')],
        ]]);
    }

    private function ruleValues(Request $request, bool $partial): array
    {
        $presence = $partial ? 'sometimes' : 'required';
        $values = $request->validate([
            'expected_revision' => ['required', 'integer', 'min:1'], 'kind' => [$presence, Rule::in(['literal', 'exception', 'regex'])],
            'category' => [$presence, Rule::in(array_keys(CatalogDefaults::CATEGORIES))], 'pattern' => [$presence, 'string', 'min:1', 'max:256'],
            'language' => [$presence, Rule::in(CatalogDefaults::LANGUAGES)],
            // An explicit empty array is the contract for all surfaces.
            'surfaces' => [$partial ? 'sometimes' : 'present', 'array', 'max:6'],
            'surfaces.*' => ['required', 'distinct', Rule::in(array_keys(CatalogDefaults::LABELS))],
            'enabled' => [$presence, 'boolean'], 'evasion' => [$presence, 'boolean'],
        ]);
        if (isset($values['pattern']) && strlen($values['pattern']) > 256) throw ValidationException::withMessages(['pattern' => ['القاعدة تتجاوز حد 256 بايت.']]);
        if (($values['kind'] ?? null) === 'regex' && ($values['evasion'] ?? false)) throw ValidationException::withMessages(['evasion' => ['استخدم نمط Regex محدودًا دون تطبيع التجاوز الإضافي.']]);
        return $values;
    }

    private function manage(Request $request): void { abort_unless($request->user()->hasPermission('settings.manage'), 403); }
    private function revision(): int { return (int) ContentModerationCatalog::query()->whereKey(1)->value('revision'); }
    private function conflict(int $revision, string $code = 'moderation_revision_conflict'): never
    {
        throw new HttpResponseException(response()->json(['message' => 'تغيرت البيانات. راجع النسخة الأحدث ثم أعد المحاولة.',
            'code' => $code, 'meta' => ['current_revision' => $revision]], 409));
    }

    private function mutate(Request $request, int $expected, callable $mutation, string $action): array
    {
        $result = DB::transaction(function () use ($request, $expected, $mutation, $action): array {
            $catalog = ContentModerationCatalog::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            if ($catalog->revision !== $expected) $this->conflict($catalog->revision);
            $extra = $mutation($catalog);
            try {
                if (isset($extra['rule']) && $extra['rule']->archived_at === null) {
                    $rule = $extra['rule'];
                    if ($rule->kind === 'regex' && $rule->evasion) throw new \InvalidArgumentException('Regex evasion is not supported.');
                    new ContentModerationEngine([['id' => $rule->key, 'kind' => $rule->kind, 'pattern' => $rule->pattern,
                        'language' => $rule->language, 'action' => $rule->kind === 'exception' ? 'allow' : 'review', 'evasion' => $rule->evasion]]);
                }
                $this->catalog->validateCandidate($this->catalog->readCatalog($catalog));
            }
            catch (\InvalidArgumentException) { throw ValidationException::withMessages(['pattern' => ['القاعدة أو حدود القاموس غير صالحة؛ لم يُحفظ التعديل.']]); }
            $catalog->revision++; $catalog->save();
            $this->audit->record($request->user(), 'content_moderation.'.$action, $catalog,
                ['revision' => $catalog->revision, 'rule_id' => isset($extra['rule']) ? $extra['rule']->id : null], $request);
            return ['revision' => $catalog->revision] + $extra;
        });
        $this->catalog->invalidate(); return $result;
    }

    private function ruleDto(ContentModerationRule $rule): array
    {
        return ['id' => $rule->id, 'key' => $rule->key, 'kind' => $rule->kind, 'category' => $rule->category,
            'pattern' => $rule->pattern, 'language' => $rule->language, 'surfaces' => $rule->surfaces,
            'enabled' => $rule->enabled, 'evasion' => $rule->evasion, 'archived_at' => $rule->archived_at?->toIso8601String(),
            'created_at' => $rule->created_at?->toIso8601String(), 'updated_at' => $rule->updated_at?->toIso8601String()];
    }

    private function eventColumns(): array
    {
        return ['id', 'actor_user_id', 'surface', 'action', 'status', 'categories', 'fields', 'rule_ids', 'reason',
            'catalog_revision', 'revision', 'created_at', 'updated_at', 'resolved_at', 'human_decision'];
    }

    private function eventDto(ContentModerationEvent $event, Request $request): array
    {
        return ['id' => $event->id, 'surface' => $event->surface, 'action' => $event->action, 'status' => $event->status,
            'categories' => $event->categories, 'fields' => $event->fields, 'rule_ids' => $event->rule_ids, 'reason' => $event->reason,
            'catalog_revision' => $event->catalog_revision, 'revision' => $event->revision,
            'can_review' => $event->status === 'pending' && $event->actor_user_id !== $request->user()->id,
            'human_decision' => $event->human_decision, 'created_at' => $event->created_at?->toIso8601String(),
            'resolved_at' => $event->resolved_at?->toIso8601String()];
    }

    private function safePendingFields(ContentModerationEvent $event): array
    {
        // Public intent does not make an unpublished identity/bank number safe
        // for broad staff visibility. Keep its encrypted candidate only for retry.
        if (in_array('personal_data', $event->categories ?? [], true)) return [];
        return array_filter(array_intersect_key($event->pending_fields ?? [], array_flip(ContentModerationService::SURFACES[$event->surface] ?? [])), 'is_string');
    }
}
