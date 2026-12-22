<?php
namespace App\Console\Commands;

use App\Services\StaffAccountProvisioner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PrepareDohaStaff extends Command
{
    protected $signature='doha:prepare-staff {--apply} {--confirm-database=}';
    protected $description='Dry-run or prepare authorized staff from private stdin; never verifies channels or transfers ownership';
    public function handle(StaffAccountProvisioner $service): int
    {
        if ($this->option('apply') && !app()->environment('testing') &&
            ($this->option('confirm-database')!=='aqer_yemen' || DB::connection()->getDatabaseName()!=='aqer_yemen' || DB::getDriverName()!=='pgsql')) {
            $this->error('The approved Doha database must be confirmed.'); return self::FAILURE;
        }
        try {
            $raw=stream_get_contents(STDIN,16385);
            if (strlen($raw)>16384) throw new \RuntimeException('Input too large.');
            $input=json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
            $result=$service->prepare($input['accounts']??[],(bool)$this->option('apply'));
            $this->line(json_encode(['apply'=>(bool)$this->option('apply'),'database'=>DB::connection()->getDatabaseName(),'accounts'=>$result],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\Throwable) {
            // Validation errors may include supplied names/numbers. Never echo.
            $this->error('Staff preparation failed safely; inspect a private diagnostic without exposing input.');
            return self::FAILURE;
        }
    }
}
