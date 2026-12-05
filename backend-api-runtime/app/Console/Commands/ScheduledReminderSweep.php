<?php

namespace App\Console\Commands;

use App\Services\ReminderSweep;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ScheduledReminderSweep extends Command
{
    protected $signature = 'reminders:sweep {--check : Check the connection and lock without processing reminders}';

    protected $description = 'Process the reminder work delegated to the scheduler';

    public function handle(): int
    {
        if (! config('background.reminders_via_scheduler') || DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('Scheduled reminders require the opted-in PostgreSQL deployment.');

            return self::FAILURE;
        }

        return DB::transaction(function (): int {
            $lock = DB::selectOne("SELECT pg_try_advisory_xact_lock(hashtext('aqer'), hashtext('scheduled_reminders'))::int AS acquired");
            if ((int) $lock->acquired !== 1) {
                $this->info('A reminder sweep is already in progress.');

                return self::SUCCESS;
            }

            if (! $this->option('check')) {
                app(ReminderSweep::class)->run();
            }

            $this->info($this->option('check') ? 'Reminder database connection and lock verified.' : 'Reminder sweep completed.');

            return self::SUCCESS;
        });
    }
}
