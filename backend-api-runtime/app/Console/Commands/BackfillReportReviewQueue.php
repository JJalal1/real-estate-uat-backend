<?php

namespace App\Console\Commands;

use App\Models\SupportCase;
use App\Models\SupportReportGroup;
use App\Services\SupportCaseService;
use App\Services\SupportReportGroups;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillReportReviewQueue extends Command
{
    protected $signature = 'support:backfill-report-queue {--apply : Relink eligible reports and create missing review tasks}';

    protected $description = 'Inspect or repair missing report review tasks without taking moderation action';

    public function handle(SupportReportGroups $reports): int
    {
        $groups = SupportReportGroup::query()->whereNull('closed_at')->whereHas('reports')
            ->whereNotExists(fn ($tasks) => $tasks->select(DB::raw(1))->from('support_tasks')
                ->where('source_type', 'report')->whereColumn('source_id', 'support_report_groups.id'));
        $ungrouped = SupportCase::query()->where('kind', 'report')->whereNull('report_group_id')
            ->whereIn('status', SupportCaseService::ACTIVE_STATUSES);
        $this->info('Open groups without review tasks: '.(clone $groups)->count());
        $this->info('Open reports without a group: '.(clone $ungrouped)->count());
        if (!$this->option('apply')) return self::SUCCESS;

        $created = 0;
        $linked = 0;
        $groups->eachById(function (SupportReportGroup $group) use ($reports, &$created): void {
            if ($reports->backfillGroup($group)) $created++;
        });
        $ungrouped->eachById(function (SupportCase $case) use ($reports, &$linked): void {
            if ($reports->backfill($case)) $linked++;
        });
        $this->info("Review tasks restored for {$created} existing groups. Ungrouped reports linked: {$linked}.");
        $this->info('Open reports still requiring manual matching: '.(clone $ungrouped)->count());

        return self::SUCCESS;
    }
}
