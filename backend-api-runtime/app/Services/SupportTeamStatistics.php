<?php

namespace App\Services;

use App\Models\Property;
use App\Models\SupportTask;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SupportTeamStatistics
{
    public function __construct(
        private readonly PropertyGovernorates $propertyGovernorates,
    ) {}

    public function forExecutive(User $actor, string $from, string $to, ?int $governorate): array
    {
        abort_unless($actor->is_platform_owner || $actor->hasRole('super_admin'), 403);
        [$start, $end] = $this->bounds($from, $to);
        $tasks = SupportTask::query()->whereNotIn('source_type', ['contact_followup', 'account_verification', 'archived_correction', 'report_contact'])
            ->when($governorate !== null, fn ($query) => $query->where('governorate_id', $governorate));
        $properties = $governorate === null ? Property::query() : $this->provinceProperties([$governorate]);
        $escalated = DB::table('support_task_events')->whereIn('support_task_id', (clone $tasks)->select('id'))
            ->whereIn('event', ['escalated', 'escalated_to_executive'])
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->distinct()->count('support_task_id');

        return ['totals' => [
            'received' => (clone $tasks)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count(),
            'escalated' => $escalated,
            'completed' => (clone $tasks)->whereIn('status', SupportTaskService::CLOSED_STATUSES)
                ->where('completed_at', '>=', $start)->where('completed_at', '<', $end)->count(),
            'overdue' => (clone $tasks)->whereIn('status', SupportTaskService::ACTIVE_STATUSES)
                ->where('sla_due_at', '<=', now())->count(),
            'published' => $properties->where('published_at', '>=', $start)->where('published_at', '<', $end)->count(),
            'from' => $from,
            'to' => $to,
        ]];
    }

    public function provinceProperties(array $governorates): \Illuminate\Database\Eloquent\Builder
    {
        return Property::query()->whereIn('properties.id', $this->propertyGovernorates->ids($governorates));
    }

    private function bounds(string $from, string $to): array
    {
        return [
            CarbonImmutable::parse($from, 'Asia/Aden')->startOfDay()->utc(),
            CarbonImmutable::parse($to, 'Asia/Aden')->addDay()->startOfDay()->utc(),
        ];
    }
}
