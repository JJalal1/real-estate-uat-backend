<?php

namespace App\Console\Commands;

use App\Services\ContentModeration\PenaltyEnforcement;
use Illuminate\Console\Command;

final class ReconcileModerationEnforcement extends Command
{
    protected $signature = 'moderation:reconcile-enforcement {--limit=100}';

    protected $description = 'Reconcile expired moderation decisions and committed, unevaluated violations';

    public function handle(PenaltyEnforcement $enforcement): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) {
            $this->error('Limit must be between 1 and 500.');
            return self::INVALID;
        }

        foreach ($enforcement->sweep($limit) as $key => $count) $this->line($key.'='.$count);
        return self::SUCCESS;
    }
}
