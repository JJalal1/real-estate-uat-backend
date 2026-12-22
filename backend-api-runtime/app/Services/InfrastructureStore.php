<?php
namespace App\Services;

use App\Models\InfrastructureProvider;
use App\Models\InfrastructureRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class InfrastructureStore
{
    public const PROVIDERS=['cloudflare'=>'Cloudflare','google-cloud'=>'Google Cloud','firebase'=>'Firebase','google-maps'=>'Google Maps','gemini'=>'Gemini','render'=>'Render','supabase'=>'Supabase'];
    public const KINDS=['service','subscription','usage','cost','invoice','payment'];
    public const PLATFORMS=['all','web','android','ios','shared'];
    public const ENVIRONMENTS=['all','doha','frankfurt','shared'];

    public function providers(): void
    {
        foreach (self::PROVIDERS as $key=>$name) InfrastructureProvider::firstOrCreate(['key'=>$key],['name'=>$name,'billing_parent'=>in_array($key,['firebase','google-maps','gemini'],true)?'google-cloud':null]);
    }

    public function filters(array $input): array
    {
        $v=validator($input,[
            'from'=>['nullable','date_format:Y-m-d'],'until'=>['nullable','date_format:Y-m-d','after_or_equal:from'],
            'environment'=>['nullable','in:'.implode(',',self::ENVIRONMENTS)],
            'platform'=>['nullable','in:'.implode(',',self::PLATFORMS)],'page'=>['nullable','integer','between:1,10000'],
            'service'=>['nullable','string','max:180'],
        ])->validate();
        $from=Carbon::parse($v['from']??now('Asia/Aden')->startOfMonth()->toDateString())->startOfDay();
        $until=Carbon::parse($v['until']??now('Asia/Aden')->toDateString())->startOfDay();
        if ($until->lt($from) || $from->diffInDays($until)>366) throw ValidationException::withMessages(['until'=>'اختر فترة لا تتجاوز سنة.']);
        return ['from'=>$from->toDateString(),'until'=>$until->toDateString(),'environment'=>$v['environment']??'all','platform'=>$v['platform']??'all','page'=>(int)($v['page']??1),'service'=>$v['service']??''];
    }

    public function query(array $filters)
    {
        return InfrastructureRecord::query()->where('period_start','<=',$filters['until'])->where('period_end','>=',$filters['from'])
            ->when($filters['environment']!=='all',fn($q)=>$q->where('environment',$filters['environment']))
            ->when($filters['platform']!=='all',fn($q)=>$q->where('platform',$filters['platform']))
            ->when(!empty($filters['service']),fn($q)=>$q->where('service_key',$filters['service']));
    }

    public function totals($query): array
    {
        // Only actual cost lines enter cost totals. Plans, usage counters,
        // invoices and Firebase child views must never charge the same line again.
        return (clone $query)->where('kind','cost')->whereNotNull('currency')->select('currency')
            ->selectRaw('SUM(cost) AS cost, SUM(credit) AS credit, COUNT(cost) AS known_cost_lines')
            ->groupBy('currency')->get()->map(fn($r)=>['currency'=>$r->currency,'cost'=>$r->cost,'credit'=>$r->credit,'known_cost_lines'=>(int)$r->known_cost_lines])->all();
    }

    public function records(InfrastructureProvider $provider, array $records): int
    {
        return DB::transaction(function () use ($provider,$records): int {
            // Serialize reconciliation for this provider, including delayed
            // imports. A stale snapshot must not replace a corrected source line.
            InfrastructureProvider::whereKey($provider->id)->lockForUpdate()->firstOrFail();
            $written=0;
            foreach ($records as $record) {
                $v=validator($record,[
                    'kind'=>['required','in:'.implode(',',self::KINDS)],'external_id'=>['required','string','max:180'],
                    'title'=>['required','string','max:240'],'source'=>['required','string','max:200'],
                    'period_start'=>['required','date_format:Y-m-d'],'period_end'=>['required','date_format:Y-m-d','after_or_equal:period_start'],
                    'environment'=>['required','in:doha,frankfurt,shared'],'platform'=>['required','in:web,android,ios,shared'],
                    'currency'=>['nullable','regex:/^[A-Z]{3}$/'],
                    'cost'=>['nullable','numeric'],'credit'=>['nullable','numeric'],'invoice_due'=>['nullable','numeric'],
                    'paid'=>['nullable','numeric','min:0'],'quantity'=>['nullable','numeric'],
                    'estimated'=>['sometimes','boolean'],'unit'=>['nullable','string','max:60'],
                    'service_key'=>['nullable','string','max:180'],'subscription_ref'=>['nullable','string','max:180'],
                    'account_ref'=>['nullable','string','max:120'],'project_ref'=>['nullable','string','max:120'],
                    'status'=>['nullable','string','max:50'],'billing_method'=>['nullable','in:free,fixed,usage,mixed,unknown'],
                    'occurred_at'=>['nullable','date'],'source_updated_at'=>['nullable','date'],
                    'details'=>['nullable','array:plan_name,frequency,renewal_at,resource_role,source_note,project_attribution,payment_reference,service_name,sku'],
                    'details.*'=>['nullable','string','max:240'],
                ])->validate();
                if ($provider->billing_parent && ($v['kind']==='cost' || isset($v['paid']))) throw ValidationException::withMessages(['provider'=>'تكلفة هذا المزود محسوبة ضمن Google Cloud.']);
                $key=['provider_id'=>$provider->id,'kind'=>$v['kind'],'external_id'=>$v['external_id']];
                $existing=InfrastructureRecord::where($key)->first();
                if ($existing?->source_updated_at && (empty($v['source_updated_at'])
                    || $existing->source_updated_at->gt(Carbon::parse($v['source_updated_at'])))) continue;
                InfrastructureRecord::updateOrCreate($key,$v);
                $written++;
            }
            $provider->update(['last_usage_at'=>InfrastructureRecord::where('provider_id',$provider->id)->whereIn('kind',['usage','cost'])->max('occurred_at'),
                'last_cost_at'=>InfrastructureRecord::where('provider_id',$provider->id)->where('kind','cost')->max('source_updated_at')]);
            return $written;
        });
    }

    public function receipt(InfrastructureRecord $record, string $file): void
    {
        if (!in_array($record->kind,['invoice','payment'],true) || !is_file($file) || filesize($file)>10*1024*1024) throw new \RuntimeException('Invalid receipt import.');
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($file);
        if (!in_array($mime,['application/pdf','image/png','image/jpeg'],true)) throw new \RuntimeException('Unsupported receipt type.');
        $path='infrastructure/'.$record->provider_id.'/receipts/'.\Illuminate\Support\Str::uuid();
        $storage=app(CloudAssetStorageService::class);
        if (app()->environment('production') && !$storage->cloudEnabled()) throw new \RuntimeException('Persistent private receipt storage is required.');
        $storage->writePrivateFromFile($path,$file,$mime);
        $record->update(['receipt_disk'=>'asset-private','receipt_path'=>$path,'receipt_mime'=>$mime,'receipt_sha256'=>hash_file('sha256',$file)]);
    }
}
