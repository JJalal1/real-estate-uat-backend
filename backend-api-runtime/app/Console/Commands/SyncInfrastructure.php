<?php
namespace App\Console\Commands;

use App\Models\InfrastructureProvider;
use App\Services\InfrastructureSources;
use App\Services\InfrastructureStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SyncInfrastructure extends Command
{
    protected $signature='infrastructure:sync {--provider=} {--from=} {--until=}';
    protected $description='Refresh cached project-scoped infrastructure records, with late-data reconciliation and no customer messages';
    public function handle(InfrastructureStore $store,InfrastructureSources $sources): int
    {
        if (!config('infrastructure.sync_enabled')) { $this->error('Infrastructure sync is disabled.'); return self::FAILURE; }
        $filters=$store->filters(['from'=>$this->option('from')?:now()->subDays(35)->toDateString(),'until'=>$this->option('until')?:now()->toDateString()]);
        $provider=$this->option('provider');
        if ($provider && !array_key_exists($provider,InfrastructureStore::PROVIDERS)) { $this->error('Unknown provider.'); return self::FAILURE; }
        $lock=Cache::lock('aqari.infrastructure.sync',900);
        if (!$lock->get()) { $this->info('Another synchronization owns the lease.'); return self::SUCCESS; }
        try {
            $store->providers();
            foreach (InfrastructureProvider::when($provider,fn($q)=>$q->where('key',$provider))->get() as $p) {
                $result=$sources->collect($p->key,$filters['from'],$filters['until']);
                DB::transaction(function () use ($p,$result,$filters,$store): void {
                    $count=$store->records($p,$result['records']);
                    $p->update(['sync_status'=>$result['status'],'status_code'=>$result['code'],'last_synced_at'=>now()]);
                    DB::table('infrastructure_sync_runs')->insert(['provider_id'=>$p->id,'period_start'=>$filters['from'],'period_end'=>$filters['until'],
                        'record_count'=>$count,'status'=>$result['status'],'status_code'=>$result['code'],'created_at'=>now(),'updated_at'=>now()]);
                });
                $this->line(json_encode(['provider'=>$p->key,'status'=>$result['status'],'code'=>$result['code'],'records'=>count($result['records'])]));
            }
        } finally { $lock->release(); }
        return self::SUCCESS;
    }
}
