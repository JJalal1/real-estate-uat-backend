<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CheckRestoredErasureLedger extends Command
{
    protected $signature = 'privacy:verify-restored-erasure {receipt-file : Trusted external JSON array of receipt UUIDs}';
    protected $description = 'Check restored data against independently retained account-erasure receipts';

    public function handle(): int
    {
        $path = (string) $this->argument('receipt-file');
        if (! is_file($path) || ! is_readable($path)) return self::FAILURE;
        $receipts = json_decode((string) file_get_contents($path), true);
        if (! is_array($receipts) || ! array_is_list($receipts) || $receipts === []) return self::FAILURE;
        foreach ($receipts as $receipt) {
            if (! is_string($receipt) || ! Str::isUuid($receipt)) return self::FAILURE;
        }

        $missing = 0;
        foreach (array_chunk(array_unique($receipts), 200) as $chunk) {
            $found = DB::table('account_erasure_receipts as receipts')
                ->join('users', 'users.id', '=', 'receipts.user_id')
                ->where('users.account_status', User::STATUS_DELETED)->whereIn('receipts.id', $chunk)->count();
            $missing += count($chunk) - $found;
        }
        if ($missing > 0) {
            $this->error("Erasure receipts missing from the restored database: $missing");
            return self::FAILURE;
        }
        $this->info('All supplied erasure receipts match deleted accounts.');

        return self::SUCCESS;
    }
}
