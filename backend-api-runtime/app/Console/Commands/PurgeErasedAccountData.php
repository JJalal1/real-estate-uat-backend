<?php

namespace App\Console\Commands;

use App\Services\ErasureCleanup;
use Illuminate\Console\Command;

final class PurgeErasedAccountData extends Command
{
    protected $signature = 'privacy:purge-erased {--limit=25 : Maximum due work items to inspect}';
    protected $description = 'Resume approved removal of retained data and media for erased accounts';

    public function handle(ErasureCleanup $cleanup): int
    {
        $counts = $cleanup->run((int) $this->option('limit'));
        $this->info(json_encode($counts, JSON_THROW_ON_ERROR));

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
