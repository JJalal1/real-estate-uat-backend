<?php

namespace App\Services\ContentModeration;

use App\Models\ModerationEnforcementPolicy;
use App\Services\AuditLogService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class EnforcementPolicy
{
    private const LOCK_KEYS = [0x41514552, 0x4d4f44];

    public const ACTIONS = ['warning', 'hide_content', 'restrict_comments', 'restrict_messages', 'restrict_publication', 'suspend_account'];

    public const REFERENCE_SEVERITIES = PenaltySimulation::PROPOSAL;

    public const REFERENCE_ACTIONS = [
        'warning' => ['enabled' => false, 'threshold' => 3, 'duration_hours' => 0],
        'hide_content' => ['enabled' => false, 'threshold' => 6, 'duration_hours' => 24],
        'restrict_comments' => ['enabled' => false, 'threshold' => 6, 'duration_hours' => 24],
        'restrict_messages' => ['enabled' => false, 'threshold' => 6, 'duration_hours' => 24],
        'restrict_publication' => ['enabled' => false, 'threshold' => 6, 'duration_hours' => 24],
        'suspend_account' => ['enabled' => false, 'threshold' => 10, 'duration_hours' => 24],
    ];

    public function __construct(private readonly AuditLogService $audit) {}

    /** Pin the active policy inside a transaction before making an enforcement decision. */
    public function current(bool $lock = false): ?ModerationEnforcementPolicy
    {
        $control = DB::table('moderation_enforcement_controls')->where('id', 1);
        if ($lock) {
            if (DB::getDriverName() === 'pgsql') {
                // A read-only worker must not need UPDATE privileges to pin policy.
                DB::select('SELECT pg_catalog.pg_advisory_xact_lock_shared(?, ?)', self::LOCK_KEYS);
            } else {
                $control->lockForUpdate();
            }
        }
        $revision = $control->value('revision');

        return $revision === null ? null : ModerationEnforcementPolicy::query()->find($revision);
    }

    public function armed(?ModerationEnforcementPolicy $policy = null): bool
    {
        if (!config('content_moderation.enforcement_enabled', false)) return false;
        $policy ??= $this->current();

        return $policy !== null && $policy->enabled && !$policy->emergency_stopped && $policy->rules !== null;
    }

    public function update(Request $request, int $expected, array $rules, bool $enabled, string $reason): ModerationEnforcementPolicy
    {
        return $this->append($request, $expected, $reason, 'settings_updated', [
            'rules' => $rules, 'enabled' => $enabled,
        ]);
    }

    public function emergency(Request $request, int $expected, bool $stopped, string $reason): ModerationEnforcementPolicy
    {
        return $this->append($request, $expected, $reason, $stopped ? 'emergency_stopped' : 'emergency_resumed', [
            'emergency_stopped' => $stopped,
        ]);
    }

    private function append(Request $request, int $expected, string $reason, string $kind, array $changes): ModerationEnforcementPolicy
    {
        return DB::transaction(function () use ($request, $expected, $reason, $kind, $changes): ModerationEnforcementPolicy {
            $postgres = DB::getDriverName() === 'pgsql';
            if ($postgres) DB::select('SELECT pg_catalog.pg_advisory_xact_lock(?, ?)', self::LOCK_KEYS);
            $policy = $this->current(lock: !$postgres);
            abort_if($policy === null, 503, 'إعدادات الإنفاذ غير متاحة.');
            if ($policy->revision !== $expected) {
                throw new HttpResponseException(response()->json([
                    'code' => 'moderation_enforcement_revision_conflict',
                    'message' => 'حُدّثت إعدادات الإنفاذ. راجع النسخة الأحدث قبل التعديل.',
                    'meta' => ['current_revision' => $policy->revision],
                ], 409));
            }

            // A switch change gets its own audit revision without resetting the points window.
            $rulesRevision = isset($changes['rules']) && $changes['rules'] !== $policy->rules
                ? $expected + 1 : $policy->rules_revision;
            $next = ModerationEnforcementPolicy::query()->create($changes + [
                'revision' => $expected + 1, 'rules_revision' => $rulesRevision, 'rules' => $policy->rules, 'enabled' => $policy->enabled,
                'emergency_stopped' => $policy->emergency_stopped, 'actor_user_id' => $request->user()->id,
                'change_kind' => $kind, 'reason' => $reason, 'created_at' => now(),
            ]);
            DB::table('moderation_enforcement_controls')->where('id', 1)->update(['revision' => $next->revision]);
            $this->audit->record($request->user(), 'content_moderation.enforcement.'.$kind, $next, [
                'previous_revision' => $expected, 'rules_revision' => $rulesRevision, 'enabled' => $next->enabled,
                'emergency_stopped' => $next->emergency_stopped,
            ], $request);

            return $next;
        }, 3);
    }
}
