<?php

namespace App\Services;

use App\Models\Governorate;
use App\Models\Property;
use App\Models\SupportTask;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SupportTeamRoutingService
{
    public static function reviewField(string $type): string
    {
        return match ($type) {
            'listing_review' => 'review_listings',
            'payment_review' => 'review_payments',
            default => 'review_reports',
        };
    }

    public function eligibleAgents(string $type, bool $available = false): Builder
    {
        $field = self::reviewField($type);
        $permission = match ($field) {
            'review_listings' => 'listings.moderate',
            'review_payments' => 'payments.review',
            default => 'support.handle_reports',
        };
        return DB::table('support_team_members as member')
            ->join('support_teams as team', 'team.id', '=', 'member.support_team_id')
            ->join('users as staff_user', 'staff_user.id', '=', 'member.user_id')
            ->where('team.is_active', true)->where('member.member_role', 'agent')
            ->where('staff_user.account_status', 'active')->whereNotNull('staff_user.phone_verified_at')
            ->when($available, fn ($staff) => $staff->where('member.is_available', true))
            ->where(fn ($staff) => $staff->whereNull('member.'.$field)->orWhere('member.'.$field, true))
            ->whereExists(fn ($roles) => $roles->selectRaw('1')->from('user_role as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')
                ->whereColumn('ur.user_id', 'member.user_id')->where('r.key', 'support_agent'))
            ->whereNotExists(fn ($denied) => $denied->selectRaw('1')->from('user_permission_overrides as o')
                ->join('permissions as p', 'p.id', '=', 'o.permission_id')->whereColumn('o.user_id', 'member.user_id')
                ->where('p.key', $permission)->where('o.effect', 'deny'))
            ->where(function ($allowed) use ($permission): void {
                $allowed->whereExists(fn ($roles) => $roles->selectRaw('1')->from('user_role as ur')
                    ->join('role_permission as rp', 'rp.role_id', '=', 'ur.role_id')
                    ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                    ->whereColumn('ur.user_id', 'member.user_id')->where('p.key', $permission))
                    ->orWhereExists(fn ($override) => $override->selectRaw('1')->from('user_permission_overrides as o')
                        ->join('permissions as p', 'p.id', '=', 'o.permission_id')
                        ->whereColumn('o.user_id', 'member.user_id')->where('p.key', $permission)->where('o.effect', 'allow'));
            });
    }

    public function fallbackTeamId(): ?int
    {
        if (!Schema::hasTable('support_teams')) return null;

        $id = DB::table('support_teams')->where('is_active', true)
            ->where('is_fallback', true)->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    public function teamId(?int $governorateId, string $type = 'support_ticket'): ?int
    {
        if (!Schema::hasTable('support_teams')) return null;

        $id = $governorateId === null ? null : $this->eligibleAgents($type, true)->where('team.is_fallback', false)->orderBy('team.id')
            ->where('team.governorate_id', $governorateId)->value('team.id');

        return $id === null ? $this->fallbackTeamId() : (int) $id;
    }

    public function route(SupportTask $task, ?int $governorateId): SupportTask
    {
        if (!Schema::hasColumn('support_tasks', 'support_team_id')) return $task;
        if ($task->support_team_id && ($task->assigned_to_user_id || !$task->isActive())) return $task;

        $teamId = $this->teamId($governorateId, $task->source_type);
        if ($teamId === null || ((int)$task->support_team_id === $teamId && $task->governorate_id == $governorateId)) return $task;
        return DB::transaction(function () use ($task, $teamId, $governorateId): SupportTask {
            $current = SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            if ($current->support_team_id && ($current->assigned_to_user_id || !$current->isActive())) return $current;
            $before = ['previous_team_id' => $current->support_team_id, 'previous_governorate_id' => $current->governorate_id];
            $current->forceFill(['support_team_id' => $teamId, 'governorate_id' => $governorateId]);
            if (!$current->isDirty()) return $current;
            $current->save();
            $this->recordRoute($current->id, $before, $teamId, $governorateId, $this->fallbackTeamId());
            return $current;
        });
    }

    private function recordRoute(int $id, array $previous, int $next, ?int $province, ?int $fallback): void
    {
        $reason = $province === null ? 'unknown_governorate' : ($next === $fallback ? 'no_eligible_member' : 'governorate_team');
        DB::table('support_task_events')->insert(['support_task_id' => $id, 'event' => 'routed', 'created_at' => now(),
            'metadata' => json_encode($previous + ['team_id' => $next, 'governorate_id' => $province, 'reason' => $reason])]);
    }

    public function refreshQueuedRouting(): void
    {
        if (request()->attributes->get(self::class) || !Schema::hasColumn('support_tasks', 'support_team_id')) return;

        request()->attributes->set(self::class, true);
        $fallback = $this->fallbackTeamId();
        if ($fallback === null) return;
        $maps = [];
        foreach (['listing_review','payment_review','support_ticket'] as $type) {
            $maps[self::reviewField($type)] = $this->eligibleAgents($type, true)
                ->where('team.is_fallback', false)->groupBy('team.governorate_id')
                ->selectRaw('team.governorate_id, min(team.id) as team_id')->pluck('team_id','governorate_id');
        }
        DB::table('support_tasks')->whereNull('assigned_to_user_id')->whereIn('status', SupportTaskService::INBOX_STATUSES)
            ->whereIn('source_type', ['listing_review','payment_review','support_ticket','report','account_verification'])
            ->where(function ($moved) use ($maps, $fallback): void {
                foreach (['review_listings'=>['listing_review'], 'review_payments'=>['payment_review'],
                    'review_reports'=>['support_ticket','report','account_verification']] as $field => $types) {
                    $map = $maps[$field];
                    $moved->orWhere(function ($group) use ($types, $map, $fallback): void {
                        $group->whereIn('source_type',$types)->where(function ($target) use ($map,$fallback): void {
                            foreach ($map as $province => $team) {
                                $target->orWhere(fn ($q) => $q->where('governorate_id',$province)
                                    ->where(fn ($q) => $q->whereNull('support_team_id')->orWhere('support_team_id','<>',$team)));
                            }
                            $target->orWhere(fn ($q) => $q->where(fn ($q) => $q->whereNull('governorate_id')->orWhereNotIn('governorate_id',$map->keys()))
                                ->where(fn ($q) => $q->whereNull('support_team_id')->orWhere('support_team_id','<>',$fallback)));
                        });
                    });
                }
            })
            ->orderBy('id')->chunkById(250, function ($rows) use ($maps, $fallback): void {
                foreach ($rows as $row) {
                    $next = $maps[self::reviewField($row->source_type)]->get($row->governorate_id) ?? $fallback;
                    if ((int)$next === (int)$row->support_team_id) continue;
                    DB::transaction(function () use ($row, $next, $fallback): void {
                        $moved = DB::table('support_tasks')->where('id',$row->id)->whereNull('assigned_to_user_id')
                            ->where('support_team_id',$row->support_team_id)->where('governorate_id',$row->governorate_id)
                            ->whereIn('status',SupportTaskService::INBOX_STATUSES)->update(['support_team_id'=>$next]);
                        if ($moved) $this->recordRoute($row->id,
                            ['previous_team_id'=>$row->support_team_id,'previous_governorate_id'=>$row->governorate_id],
                            (int)$next,$row->governorate_id,$fallback);
                    });
                }
            });
    }

    public function memberTeamIds(User $user, bool $agentsOnly = false): array
    {
        if (!Schema::hasTable('support_team_members')) return [];

        return DB::table('support_team_members as member')
            ->join('support_teams as team', 'team.id', '=', 'member.support_team_id')
            ->where('member.user_id', $user->id)->where('team.is_active', true)
            ->when($agentsOnly, fn ($query) => $query->where('member.member_role', 'agent'))
            ->pluck('team.id')->map(fn ($id) => (int) $id)->all();
    }

    public function managedTeamIds(User $actor): array
    {
        if (!Schema::hasTable('support_teams')) return [];

        $teams = DB::table('support_teams as team')->where('team.is_active', true);
        if (!$actor->is_platform_owner && !$actor->hasRole('super_admin')) {
            $teams->where(function ($query) use ($actor): void {
                $query->where('team.manager_user_id', $actor->id)
                    ->orWhereExists(function ($member) use ($actor): void {
                        $member->selectRaw('1')->from('support_team_members as member')
                            ->whereColumn('member.support_team_id', 'team.id')->where('member.user_id', $actor->id)
                            ->where('member.member_role', 'manager');
                    });
            });
        }

        return $teams->pluck('team.id')->map(fn ($id) => (int) $id)->all();
    }

    public function listingGovernorateId(?Property $property): ?int
    {
        if ($property?->latitude !== null && $property->longitude !== null) {
            $place = app(YemenGovernorateCatalog::class)->locate((float) $property->latitude, (float) $property->longitude, null);
            if ($place['code']) {
                $matched = Governorate::query()->where('is_active', true)->where('code', $place['code'])->value('id');
                if ($matched) return (int) $matched;
            }
        }
        if ($property?->geo_cell_id && Schema::hasTable('geo_cells')) {
            $id = DB::table('geo_cells')->where('id', $property->geo_cell_id)->value('governorate_id');
            if ($id) return app(PropertyGovernorates::class)->canonicalId((int) $id);
        }

        return $this->governorateIdFromName($property?->address);
    }

    public function governorateIdFromName(mixed $name): ?int
    {
        if (!is_string($name) || !Schema::hasTable('governorates')) return null;

        $needle = $this->normalize(SanaaRegion::text($name));
        if ($needle === '') return null;

        // Structured listing addresses put the selected governorate first.
        // Later parts can include another governorate's name as a street or district.
        if (preg_match('/^محافظه\s*:\s*(?:محافظه\s+)?([^،,\-]+)/u', $needle, $matches)) {
            $needle = trim($matches[1]);
        }

        $candidates = [];
        foreach (Governorate::query()->where('is_active', true)->get(['id', 'name_ar', 'name_en']) as $governorate) {
            foreach ([$governorate->name_ar, $governorate->name_en] as $alias) {
                $alias = $this->normalize((string) $alias);
                if ($needle === $alias) return (int) $governorate->id;
                if ($alias !== '' && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($alias, '/').'(?![\p{L}\p{N}])/u', $needle)) {
                    $candidates[(int) $governorate->id] = true;
                }
            }
        }

        return count($candidates) === 1 ? array_key_first($candidates) : null;
    }

    private function normalize(string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', mb_strtolower($text)) ?? $text;

        return trim(strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ؤ' => 'و', 'ئ' => 'ي', 'ة' => 'ه']));
    }
}
