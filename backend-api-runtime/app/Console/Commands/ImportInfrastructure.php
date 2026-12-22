<?php
namespace App\Console\Commands;

use App\Models\InfrastructureProvider;
use App\Models\InfrastructureRecord;
use App\Services\InfrastructureStore;
use Illuminate\Console\Command;

class ImportInfrastructure extends Command
{
    protected $signature='infrastructure:import {provider} {--file=} {--receipt=} {--record=}';
    protected $description='Import a private, provenance-labelled provider snapshot or an official private receipt';
    public function handle(InfrastructureStore $store): int
    {
        $key=(string)$this->argument('provider');
        if (!array_key_exists($key,InfrastructureStore::PROVIDERS)) { $this->error('Unknown provider.'); return self::FAILURE; }
        $store->providers(); $provider=InfrastructureProvider::where('key',$key)->firstOrFail();
        try {
            if ($path=$this->option('receipt')) {
                $record=InfrastructureRecord::where('provider_id',$provider->id)->findOrFail($this->option('record'));
                $store->receipt($record,$path); $this->info('Official receipt stored privately.'); return self::SUCCESS;
            }
            $path=(string)$this->option('file');
            if (!is_file($path) || filesize($path)>10*1024*1024) throw new \RuntimeException('Invalid snapshot.');
            $input=json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
            validator($input,['records'=>['required','array','max:10000'],'status'=>['required','in:ok,partial,needs_permission,not_configured'],
                'code'=>['nullable','regex:/^[A-Z0-9_]{1,80}$/D'],'collected_at'=>['required','date']])->validate();
            $count=$store->records($provider,$input['records']);
            $provider->update(['sync_status'=>$input['status'],'status_code'=>$input['code']??null,'last_synced_at'=>$input['collected_at']]);
            $this->line(json_encode(['provider'=>$key,'records'=>$count,'status'=>$input['status']]));
            return self::SUCCESS;
        } catch (\Throwable) { $this->error('Private import rejected; no input is echoed.'); return self::FAILURE; }
    }
}
