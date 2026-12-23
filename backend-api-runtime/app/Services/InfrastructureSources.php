<?php
namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

final class InfrastructureSources
{
    private array $records=[];
    private array $problems=[];
    private string $from;
    private string $until;

    public function collect(string $provider, string $from, string $until): array
    {
        $this->records=[]; $this->problems=[]; $this->from=$from; $this->until=$until;
        try {
            match($provider) {
                'cloudflare'=>$this->cloudflare(), 'google-cloud'=>$this->google(),
                'firebase'=>$this->firebase(), 'render'=>$this->render(), 'supabase'=>$this->supabase(),
                'google-maps'=>$this->maps(), 'gemini'=>$this->gemini(),
                default=>$this->unavailable('SOURCE_NOT_CONFIGURED'),
            };
        } catch (\Throwable) { $this->problems[]='PROVIDER_UNAVAILABLE'; }
        return ['records'=>$this->records,'status'=>$this->problems===[]?'ok':($this->records!==[]?'partial':'needs_permission'),
            'code'=>$this->problems[0]??null];
    }

    private function unavailable(string $code): void { $this->problems[]=$code; }
    private function read(string $base,string $path,string $token,array $query=[]): ?array
    {
        try {
            $request=Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(12);
            if (str_ends_with((string)parse_url($base,PHP_URL_HOST),'.googleapis.com')) {
                $request=$request->withHeaders(['X-Goog-User-Project'=>'aqer-yemen']);
            }
            $response=$request->get($base.$path,$query);
            if (!$response->successful()) {
                $this->problems[]=match($response->status()){401,403=>'BILLING_OR_RESOURCE_READ_REQUIRED',429=>'PROVIDER_RATE_LIMITED',default=>'PROVIDER_UNAVAILABLE'};
                return null;
            }
            $value=$response->json();
            if (!is_array($value)) { $this->problems[]='PROVIDER_RESPONSE_INVALID'; return null; }
            return $value;
        } catch (\Throwable) { $this->problems[]='PROVIDER_UNAVAILABLE'; return null; }
    }
    private function add(string $kind,string $id,string $title,string $source,array $values=[]): void
    {
        $this->records[]=array_merge(['kind'=>$kind,'external_id'=>$id,'title'=>mb_substr($title,0,240),'source'=>$source,
            'environment'=>'shared','platform'=>'shared','period_start'=>$this->from,'period_end'=>$this->until],$values);
    }

    private function cloudflare(): void
    {
        $token=(string)config('infrastructure.cloudflare.token'); $account=(string)config('infrastructure.cloudflare.account_id');
        if ($token==='' || !preg_match('/^[a-f0-9]{32}$/D',$account)) { $this->unavailable('CLOUDFLARE_READ_CREDENTIAL_REQUIRED'); return; }
        $base='https://api.cloudflare.com/client/v4';
        $zones=$this->read($base,'/zones',$token,['name'=>'aqariye.com','account.id'=>$account]);
        $zoneIds=[];
        foreach ($zones['result']??[] as $zone) {
            if (($zone['name']??null)!=='aqariye.com' || ($zone['account']['id']??null)!==$account) continue;
            $zoneIds[]=$zone['id'];
            $this->add('service','zone:'.$zone['id'],'aqariye.com — DNS / CDN','Cloudflare Zones API',[
                'account_ref'=>$account,'project_ref'=>'aqer-yemen','environment'=>'doha','status'=>$zone['status']??'unknown',
                'billing_method'=>str_contains(strtolower($zone['plan']['name']??''),'free')?'free':'unknown',
                'details'=>['plan_name'=>$zone['plan']['name']??'غير متاح','resource_role'=>'توجيه النطاق وحمايته']]);
        }
        $subscriptions=$this->read($base,'/accounts/'.$account.'/subscriptions',$token);
        foreach ($subscriptions['result']??[] as $item) {
            if (!is_array($item) || empty($item['id'])) continue;
            $zone=$item['zone']['id']??null;
            if ($zone && !in_array($zone,$zoneIds,true)) continue;
            $this->add('subscription',(string)$item['id'],$item['rate_plan']['public_name']??$item['rate_plan']['id']??'اشتراك Cloudflare','Cloudflare Subscriptions API',[
                'account_ref'=>$account,'project_ref'=>$zone?'aqer-yemen':null,'status'=>$item['state']??'unknown',
                'currency'=>is_string($item['currency']??null)?strtoupper($item['currency']):($item['currency']??null),'cost'=>$item['price']??null,'billing_method'=>isset($item['price']) && (float)$item['price']===0.0?'free':'mixed',
                'details'=>['frequency'=>$item['frequency']??'غير متاح','renewal_at'=>$item['current_period_end']??'غير متاح',
                    'project_attribution'=>$zone?'نطاق عقاري المثبت':'مورد حساب مشترك؛ لا توزيع على منصة']]);
        }
        // This source is deprecated by Cloudflare; keep its status explicit and
        // isolate it so an unavailable usage endpoint cannot invent zero cost.
        $usage=$this->read($base,'/accounts/'.$account.'/billing/usage',$token,['since'=>$this->from.'T00:00:00Z','until'=>$this->until.'T23:59:59Z','time_delta'=>'day','limit'=>400]);
        $units=['workersRequests'=>'request','workersKVReads'=>'read','streamMinutesViewed'=>'minute','imageResizingRequests'=>'request','loadBalancingQueries'=>'query','argoAcceleratedBytes'=>'byte','mediaUniqueTransformations'=>'transformation','spectrumBytesTransferred'=>'byte','rateLimitingRequestsAllowed'=>'request'];
        foreach ($usage['result']??[] as $point) {
            if (!isset($point['ts']) || !is_numeric($point['ts'])) continue;
            $day=Carbon::createFromTimestampUTC((int)$point['ts'])->toDateString();
            foreach ($units as $metric=>$unit) if (isset($point[$metric]) && is_numeric($point[$metric])) {
                $this->add('usage',$day.':'.$metric,$metric,'Cloudflare Billing Usage API (deprecated)',[
                    'account_ref'=>$account,'period_start'=>$day,'period_end'=>$day,'quantity'=>$point[$metric],'unit'=>$unit,
                    'service_key'=>$metric,'occurred_at'=>$day.'T00:00:00Z','source_updated_at'=>now()->toIso8601String(),
                    'details'=>['project_attribution'=>'حساب مشترك؛ غير منسوب لمنصة']]);
            }
        }
        $page=1;
        do {
            $history=$this->read($base,'/accounts/'.$account.'/billing/history',$token,['per_page'=>50,'page'=>$page]);
            foreach ($history['result']??[] as $item) {
                if (empty($item['id']) || empty($item['occurred_at'])) continue;
                $day=Carbon::parse($item['occurred_at'])->toDateString();
                if ($day<$this->from || $day>$this->until) continue;
                $payment=in_array($item['type']??'',['payment','payment_received'],true)
                    && in_array(strtolower($item['status']??''),['paid','successful','succeeded'],true)
                    && !empty($item['receipt_id']);
                $this->add($payment?'payment':'invoice',(string)$item['id'],mb_substr($item['description']??'سجل فوترة Cloudflare',0,240),'Cloudflare Billing History API',[
                    'account_ref'=>$account,'period_start'=>$day,'period_end'=>$day,'occurred_at'=>$item['occurred_at'],
                    'currency'=>is_string($item['currency']??null)?strtoupper($item['currency']):($item['currency']??null),'cost'=>$payment?null:($item['amount']??null),
                    'invoice_due'=>$payment?null:($item['amount_to_pay']??null),'paid'=>$payment?abs((float)$item['amount']):null,
                    'status'=>$item['status']??'unknown','details'=>['payment_reference'=>(string)($item['receipt_id']??''),
                        'project_attribution'=>'سجل الحساب الرسمي؛ لا يُنسب لمشروع أو اشتراك دون رابط مصدر مثبت']]);
            }
            $pages=(int)($history['result_info']['total_pages']??1); $page++;
        } while ($history!==null && $page<=$pages && $page<=20);
        if ($pages>=20) $this->unavailable('BILLING_HISTORY_PAGINATION_LIMIT');
    }

    private function google(): void
    {
        $token=app(GoogleCloudServiceAccount::class)->token();
        $project='aqer-yemen';
        $run=$this->read('https://run.googleapis.com','/v2/projects/'.$project.'/locations/me-central1/services',$token);
        foreach ($run['services']??[] as $resource) {
            $name=basename($resource['name']);
            $this->add('service','run:'.$name,$name,'Google Cloud Run API',['project_ref'=>$project,'environment'=>'doha',
                'status'=>$resource['terminalCondition']['state']??'unknown','billing_method'=>'usage',
                'details'=>['resource_role'=>'Cloud Run — '.($resource['template']['serviceAccount']??'')]]);
        }
        $sql=$this->read('https://sqladmin.googleapis.com','/sql/v1beta4/projects/'.$project.'/instances',$token);
        foreach ($sql['items']??[] as $resource) $this->add('service','sql:'.$resource['name'],$resource['name'],'Cloud SQL Admin API',[
            'project_ref'=>$project,'environment'=>'doha','status'=>$resource['state']??'unknown','billing_method'=>'usage',
            'details'=>['resource_role'=>'Cloud SQL','plan_name'=>$resource['settings']['tier']??'غير متاح','source_note'=>'إيقاف المثيل لا يعني أن تكلفة القرص صفر.']]);
        $bucket=$this->read('https://storage.googleapis.com','/storage/v1/b/aqer-yemen-media',$token);
        if ($bucket) $this->add('service','gcs:aqer-yemen-media','aqer-yemen-media','Cloud Storage Bucket API',[
            'project_ref'=>$project,'environment'=>'doha','status'=>'configured','billing_method'=>'usage','details'=>['resource_role'=>'الوسائط الخاصة','plan_name'=>$bucket['storageClass']??'غير متاح']]);
        $this->operationalUsage($token);
        $table=(string)config('infrastructure.google.billing_table');
        if (!preg_match('/^[a-z][a-z0-9-]{4,61}\.[a-zA-Z_][a-zA-Z0-9_]{0,100}\.[a-zA-Z_][a-zA-Z0-9_]{0,200}$/D',$table)) { $this->unavailable('BILLING_EXPORT_REFERENCE_REQUIRED'); return; }
        $projects=array_values(array_filter([$project,(string)config('infrastructure.google.gemini_project')]));
        $parts=explode('.',$table);
        if ($parts[0]!=='aqer-yemen' || $parts[1]!=='aqari_billing_export') { $this->unavailable('BILLING_EXPORT_TARGET_REJECTED'); return; }
        $meta=$this->read('https://bigquery.googleapis.com','/bigquery/v2/projects/'.$parts[0].'/datasets/'.$parts[1].'/tables/'.$parts[2],$token);
        if ($meta===null) return;
        if (($meta['location']??null)!=='me-central1') { $this->unavailable('BILLING_EXPORT_LOCATION_REJECTED'); return; }
        // An empty first export is pending, never proof that usage or payment is zero.
        if (!isset($meta['numRows']) || (int)$meta['numRows']===0) { $this->unavailable('BILLING_EXPORT_PENDING'); return; }
        $partition=isset($meta['timePartitioning']) && empty($meta['timePartitioning']['field'])
            ? ' AND (_PARTITIONTIME >= TIMESTAMP(@since) OR _PARTITIONTIME IS NULL)' : '';
        $query='SELECT DATE(usage_start_time) AS day, project.id AS project_id, service.id AS service_id, service.description AS service_name, sku.id AS sku_id, currency, usage.unit AS unit, SUM(usage.amount) AS quantity, SUM(cost) AS cost, SUM(IFNULL((SELECT SUM(c.amount) FROM UNNEST(credits) c),0)) AS credit, MAX(export_time) AS updated_at FROM `'.$table.'` WHERE project.id IN UNNEST(@projects) AND usage_start_time >= TIMESTAMP(@since) AND usage_start_time < TIMESTAMP(@until)'.$partition.' GROUP BY 1,2,3,4,5,6,7';
        $body=['query'=>$query,'useLegacySql'=>false,'location'=>'me-central1','parameterMode'=>'NAMED','maximumBytesBilled'=>'10485760',
            'queryParameters'=>[['name'=>'projects','parameterType'=>['type'=>'ARRAY','arrayType'=>['type'=>'STRING']],'parameterValue'=>['arrayValues'=>array_map(fn($v)=>['value'=>$v],$projects)]],
                ['name'=>'since','parameterType'=>['type'=>'STRING'],'parameterValue'=>['value'=>$this->from]],
                ['name'=>'until','parameterType'=>['type'=>'STRING'],'parameterValue'=>['value'=>Carbon::parse($this->until)->addDay()->toDateString()]]]];
        $endpoint='https://bigquery.googleapis.com/bigquery/v2/projects/'.$project.'/queries';
        $dry=Http::withToken($token)->withoutRedirecting()->connectTimeout(3)->timeout(15)->post($endpoint,$body+['dryRun'=>true]);
        if (!$dry->successful() || $dry->json('totalBytesProcessed')===null || !is_numeric($dry->json('totalBytesProcessed')) || (int)$dry->json('totalBytesProcessed')>10485760) { $this->unavailable('BILLING_QUERY_PERMISSION_OR_BUDGET_REQUIRED'); return; }
        $response=Http::withToken($token)->withoutRedirecting()->connectTimeout(3)->timeout(15)->post($endpoint,$body+['timeoutMs'=>10000]);
        if (!$response->successful() || !$response->json('jobComplete')) { $this->unavailable('BILLING_EXPORT_PENDING'); return; }
        $names=array_column($response->json('schema.fields',[]),'name');
        foreach ($response->json('rows',[]) as $row) {
            $values=array_column($row['f'],'v'); $v=array_combine($names,$values);
            if (!in_array($v['project_id']??null,$projects,true)) continue;
            $id=hash('sha256',implode('|',[$v['day'],$v['project_id'],$v['service_id'],$v['sku_id'],$v['currency'],$v['unit']]));
            $this->add('cost',$id,$v['service_name'],'Google Cloud Billing Export: '.$table,[
                'project_ref'=>$v['project_id'],'environment'=>'doha','period_start'=>$v['day'],'period_end'=>$v['day'],'occurred_at'=>$v['day'].'T00:00:00Z',
                'service_key'=>$v['service_id'],'currency'=>$v['currency'],'cost'=>$v['cost'],'credit'=>$v['credit'],'quantity'=>$v['quantity'],'unit'=>$v['unit'],
                'source_updated_at'=>isset($v['updated_at'])?Carbon::createFromTimestampUTC((float)$v['updated_at'])->toIso8601String():null,
                'details'=>['service_name'=>$v['service_name'],'sku'=>$v['sku_id'],'project_attribution'=>'مشروع مثبت؛ المنصة مشتركة']]);
        }
        if ($response->json('pageToken')) $this->unavailable('BILLING_EXPORT_PAGINATION_REQUIRED');
    }

    private function operationalUsage(string $token): void
    {
        // These are operational counts, not billable cost estimates. Aggregate
        // revisions and response codes once per service, within this project.
        $data=$this->read('https://monitoring.googleapis.com','/v3/projects/aqer-yemen/timeSeries',$token,[
            'filter'=>'project = "aqer-yemen" AND metric.type = "run.googleapis.com/request_count" AND resource.type = "cloud_run_revision" AND resource.labels.location = "me-central1"',
            'interval.startTime'=>$this->from.'T00:00:00Z',
            'interval.endTime'=>min(Carbon::parse($this->until)->addDay()->toIso8601String(),now()->toIso8601String()),
            'aggregation.alignmentPeriod'=>'86400s','aggregation.perSeriesAligner'=>'ALIGN_SUM',
            'aggregation.crossSeriesReducer'=>'REDUCE_SUM','aggregation.groupByFields'=>'resource.labels.service_name',
            'view'=>'FULL','pageSize'=>1000,
        ]);
        foreach ($data['timeSeries']??[] as $series) {
            $service=$series['resource']['labels']['service_name']??null;
            if (!is_string($service) || !preg_match('/^[a-z][a-z0-9-]{0,62}$/D',$service)) continue;
            foreach ($series['points']??[] as $point) {
                $count=$point['value']['int64Value']??null; $end=$point['interval']['endTime']??null;
                if (!is_numeric($count) || (float)$count<0 || !is_string($end)) continue;
                $day=Carbon::parse($end)->subSecond()->toDateString();
                if ($day<$this->from || $day>$this->until) continue;
                $this->add('usage','run-requests:'.$service.':'.$day,$service.' — الطلبات','Google Cloud Monitoring API',[
                    'project_ref'=>'aqer-yemen','environment'=>'doha','service_key'=>'run:'.$service,
                    'period_start'=>$day,'period_end'=>$day,'quantity'=>$count,'unit'=>'request',
                    'occurred_at'=>$end,'source_updated_at'=>now()->toIso8601String(),
                    'details'=>['source_note'=>'تجميع يومي UTC عبر المراجعات؛ ليس بند فوترة أو توزيعًا على تطبيق.']]);
            }
        }
        if (!empty($data['nextPageToken'])) $this->unavailable('MONITORING_PAGINATION_LIMIT');
    }

    private function firebase(): void
    {
        $token=app(GoogleCloudServiceAccount::class)->token();
        foreach (['webApps'=>'web','androidApps'=>'android','iosApps'=>'ios'] as $kind=>$platform) {
            $apps=$this->read('https://firebase.googleapis.com','/v1beta1/projects/aqer-yemen/'.$kind,$token);
            foreach ($apps['apps']??[] as $app) $this->add('service',$app['appId'],$app['displayName']??$app['appId'],'Firebase Management API',[
                'project_ref'=>'aqer-yemen','environment'=>'doha','platform'=>$platform,'status'=>'configured','billing_method'=>'usage',
                'details'=>['resource_role'=>'تسجيل تطبيق Firebase','source_note'=>'تكلفة Firebase تُحتسب مرة واحدة ضمن Google Cloud.']]);
        }
    }
    private function maps(): void
    {
        $token=app(GoogleCloudServiceAccount::class)->token();
        $data=$this->read('https://serviceusage.googleapis.com','/v1/projects/aqer-yemen/services',$token,['filter'=>'state:ENABLED','pageSize'=>200]);
        foreach ($data['services']??[] as $service) {
            $key=$service['config']['name']??'';
            if (!preg_match('/maps|places|geocod/i',$key)) continue;
            $this->add('service',$key,$service['config']['title']??$key,'Google Service Usage API',[
                'project_ref'=>'aqer-yemen','environment'=>'doha','status'=>$service['state']??'unknown','billing_method'=>'usage',
                'details'=>['resource_role'=>'اعتماد الخرائط القائم؛ دون عرض مفتاح','source_note'=>'التكلفة ضمن Google Cloud فقط.']]);
        }
    }
    private function gemini(): void
    {
        $rows=\Illuminate\Support\Facades\DB::table('ai_task_usage')->whereBetween('day',[$this->from,$this->until])->get();
        foreach ($rows as $row) foreach (['requests'=>'request','input_tokens'=>'input_token','output_tokens'=>'output_token','thinking_tokens'=>'thinking_token'] as $metric=>$unit) {
            $this->add('usage',hash('sha256',implode('|',[$row->day,$row->task,$row->model,$row->outcome,$metric])), $row->task.' — '.$row->model,'Laravel ai_task_usage',[
                'environment'=>'doha','project_ref'=>(string)config('infrastructure.google.gemini_project')?:null,
                'period_start'=>(string)$row->day,'period_end'=>(string)$row->day,'quantity'=>(int)$row->$metric,'unit'=>$unit,
                'service_key'=>$row->task.':'.$row->model,'occurred_at'=>$row->day.'T00:00:00Z','source_updated_at'=>now()->toIso8601String(),
                'status'=>$row->outcome,'details'=>['source_note'=>'عدادات Laravel؛ ليست فاتورة أو رصيد المزود.']]);
        }
        $this->unavailable('GEMINI_OFFICIAL_COST_SOURCE_REQUIRED');
    }

    private function render(): void
    {
        $token=(string)config('infrastructure.render.token'); $ids=config('infrastructure.render.service_ids',[]);
        if ($token==='' || $ids===[]) { $this->unavailable('RENDER_READ_CREDENTIAL_REQUIRED'); return; }
        foreach ($ids as $id) {
            if (!preg_match('/^srv-[a-z0-9]+$/D',$id)) continue;
            $service=$this->read('https://api.render.com','/v1/services/'.$id,$token);
            if ($service) $this->add('service',$id,$service['name']??$id,'Render Services API',[
                'environment'=>($service['serviceDetails']['region']??'')==='frankfurt'?'frankfurt':'shared','project_ref'=>'aqer-legacy','status'=>$service['suspended']??'unknown','billing_method'=>'unknown',
                'details'=>['plan_name'=>$service['serviceDetails']['plan']??'غير متاح','source_note'=>'المبالغ المدفوعة تحتاج فاتورة أو إيصالًا رسميًا.']]);
        }
        $this->unavailable('OFFICIAL_INVOICE_IMPORT_REQUIRED');
    }
    private function supabase(): void
    {
        $token=(string)config('infrastructure.supabase.token'); $ids=config('infrastructure.supabase.project_ids',[]);
        if ($token==='' || $ids===[]) { $this->unavailable('SUPABASE_READ_CREDENTIAL_REQUIRED'); return; }
        $projects=$this->read('https://api.supabase.com','/v1/projects',$token);
        foreach ($projects??[] as $project) {
            if (!is_array($project) || !in_array($project['id']??'',$ids,true)) continue;
            $this->add('service',$project['id'],$project['name']??$project['id'],'Supabase Management API',[
                'environment'=>($project['region']??'')==='eu-central-1'?'frankfurt':'shared','project_ref'=>$project['id'],'status'=>$project['status']??'unknown','billing_method'=>'unknown',
                'details'=>['resource_role'=>'مصدر PostgreSQL السابق؛ دون اتصال ببياناته']]);
        }
        $this->unavailable('OFFICIAL_INVOICE_IMPORT_REQUIRED');
    }
}
