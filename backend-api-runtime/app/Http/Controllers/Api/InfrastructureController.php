<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InfrastructureProvider;
use App\Models\InfrastructureRecord;
use App\Services\InfrastructureStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class InfrastructureController extends Controller
{
    public function index(Request $request, InfrastructureStore $store)
    {
        $filters=$store->filters($request->query());
        $items=InfrastructureProvider::orderBy('id')->get()->map(function ($provider) use ($store,$filters) {
            $provider->setAttribute('cost_totals',$provider->billing_parent ? []:$store->totals($store->query($filters)->where('provider_id',$provider->id)));
            $provider->setAttribute('stale',$provider->last_synced_at?->lt(now()->subHours((int)config('infrastructure.stale_hours')))??false);
            return $provider;
        });
        $query=$store->query($filters);
        return response()->json(['data'=>['items'=>$items,'totals'=>$store->totals($query),'overview'=>$store->overview($query),'filters'=>$filters,
            'shared_attribution'=>'الموارد المشتركة محسوبة مرة واحدة؛ لا تُنسب لمنصة دون دليل.','read_only'=>true]]);
    }
    public function show(Request $request, string $provider, InfrastructureStore $store)
    {
        $p=InfrastructureProvider::where('key',$provider)->firstOrFail();
        $filters=$store->filters($request->query());
        $kind=$request->query('kind');
        abort_if($kind!==null && !in_array($kind,[...InfrastructureStore::KINDS,'documents'],true),422);
        $query=$store->query($filters)->where('provider_id',$p->id);
        if ($kind) $query->whereIn('kind',$kind==='documents'?['invoice','payment']:[$kind]);
        $records=$query->orderByDesc('period_start')->orderByDesc('id')->paginate(50,['*'],'page',$filters['page']);
        $series=$store->query($filters)->where('provider_id',$p->id)->whereIn('kind',['cost','usage'])
            ->orderBy('period_start')->limit(2001)->get(['period_start','service_key','currency','cost','quantity','unit','estimated','kind']);
        return response()->json(['data'=>['provider'=>$p,'items'=>$records->items(),'totals'=>$store->totals($store->query($filters)->where('provider_id',$p->id)),
            'filters'=>$filters,'series'=>$series->take(2000),'series_truncated'=>$series->count()>2000],
            'meta'=>['current_page'=>$records->currentPage(),'last_page'=>$records->lastPage(),'total'=>$records->total()]]);
    }
    public function record(string $provider, int $record)
    {
        $p=InfrastructureProvider::where('key',$provider)->firstOrFail();
        $r=InfrastructureRecord::where('provider_id',$p->id)->findOrFail($record);
        $linked=$r->kind==='subscription' ? InfrastructureRecord::where('provider_id',$p->id)->where('subscription_ref',$r->external_id)->whereIn('kind',['cost','usage','invoice','payment'])->orderBy('period_start')->limit(1000)->get() : [];
        return response()->json(['data'=>['provider'=>$p,'record'=>$r,'linked'=>$linked,'receipt_available'=>$r->receipt_path!==null]]);
    }
    public function records(Request $request,InfrastructureStore $store)
    {
        $filters=$store->filters($request->query()); $kind=(string)$request->query('kind','service');
        abort_unless(in_array($kind,[...InfrastructureStore::KINDS,'documents'],true),422);
        $query=$store->query($filters)->with('provider:id,key,name')->whereIn('kind',$kind==='documents'?['invoice','payment']:[$kind]);
        $items=$query->orderByDesc('period_start')->orderByDesc('id')->paginate(50,['*'],'page',$filters['page']);
        return response()->json(['data'=>['items'=>$items->items(),'filters'=>$filters],
            'meta'=>['current_page'=>$items->currentPage(),'last_page'=>$items->lastPage(),'total'=>$items->total()]]);
    }
    public function series(Request $request,InfrastructureStore $store)
    {
        $filters=$store->filters($request->query());
        $service=$request->validate(['service'=>['nullable','string','max:180']])['service']??null;
        $query=$store->query($filters)->whereIn('kind',['cost','usage'])->when($service,fn($q)=>$q->where('service_key',$service));
        $groups=['period_start','service_key','currency','unit','kind'];
        $items=$query->select($groups)->selectRaw('SUM(cost) as cost, SUM(quantity) as quantity')->groupBy(...$groups)->orderBy('period_start')->limit(2001)->get();
        return response()->json(['data'=>['items'=>$items->take(2000),'truncated'=>$items->count()>2000,'filters'=>$filters]]);
    }
    public function receipt(string $provider, int $record)
    {
        $p=InfrastructureProvider::where('key',$provider)->firstOrFail();
        $r=InfrastructureRecord::where('provider_id',$p->id)->whereIn('kind',['invoice','payment'])->findOrFail($record);
        abort_unless($r->receipt_disk==='asset-private' && is_string($r->receipt_path)
            && preg_match('#^infrastructure/'.$p->id.'/receipts/[a-f0-9-]{36}$#D',$r->receipt_path)
            && preg_match('/^[a-f0-9]{64}$/D',(string)$r->receipt_sha256),404,'لم يُرفق إيصال رسمي لهذا السجل.');
        try { $bytes=app(\App\Services\CloudAssetStorageService::class)->readBytes($r->receipt_path,true); }
        catch (\Throwable) { abort(503,'تعذّر فتح الإيصال الخاص.'); }
        abort_unless(hash_equals($r->receipt_sha256,hash('sha256',$bytes)),409,'لم تطابق بصمة الإيصال المحفوظ.');
        $name='receipt-'.$r->id.match($r->receipt_mime){'application/pdf'=>'.pdf','image/png'=>'.png',default=>'.jpg'};
        return response($bytes,200,['Content-Type'=>$r->receipt_mime,'Content-Disposition'=>'attachment; filename="'.$name.'"',
            'X-Content-Type-Options'=>'nosniff','Cache-Control'=>'private, no-store','Pragma'=>'no-cache']);
    }
}
