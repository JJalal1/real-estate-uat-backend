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
            'payment_review', ReceivableFollowUpService::SOURCE_TYPE => 'review_payments',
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
            ->whereNotExists(fn ($restriction) => $restriction->selectRaw('1')->from('support_moderation_actions as restriction')
                ->whereColumn('restriction.user_id', 'staff_user.id')->where('restriction.scope', 'account')
                ->whereNull('restriction.lifted_at')
                ->where(fn ($active) => $active->whereNull('restriction.expires_at')->orWhere('restriction.expires_at', '>', now())))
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
            ->where('code', 'general-support')->value('id');

        return $id === null ? null : (int) $id;
    }

    public function route(SupportTask $task, ?int $governorateId): SupportTask
    {
        $centerId = $this->fallbackTeamId();
        if ($centerId === null) return $task;

        return DB::transaction(function () use ($task, $centerId, $governorateId): SupportTask {
            $current = SupportTask::query()->lockForUpdate()->findOrFail($task->id);
            $current->forceFill([
                'support_team_id' => $centerId,
                'governorate_id' => $governorateId ?? $current->governorate_id,
            ]);
            if ($current->isDirty()) $current->save();

            return $current;
        });
    }

    public function ensureSupportAgent(User $user): ?int
    {
        if (!$user->isActive() || !$user->hasRole('support_agent')) return null;
        $centerId = $this->fallbackTeamId();
        if ($centerId === null) return null;

        $identity = ['support_team_id' => $centerId, 'user_id' => $user->id];
        if (!DB::table('support_team_members')->where($identity)->exists()) {
            DB::table('support_team_members')->insertOrIgnore($identity + [
                'member_role' => 'agent', 'is_available' => true, 'capacity' => 10,
                'joined_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $centerId;
    }

    public function memberTeamIds(User $user): array
    {
        $centerId = $this->ensureSupportAgent($user);

        return $centerId === null ? [] : [$centerId];
    }

    public function managedTeamIds(User $actor): array
    {
        if (!$actor->isActive() || !$actor->hasPermission('support.manage')) return [];
        $centerId = $this->fallbackTeamId();

        return $centerId === null ? [] : [$centerId];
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
