<?php

namespace App\Http\Middleware;

use App\Services\FirebaseAppCheck;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

class ObserveFirebaseAppCheck
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode=config('firebase_app_check.mode');
        if (!in_array($mode,['observe','require_proof'],true)) {
            $request->attributes->set('firebase_app_check','off');
            return $next($request);
        }
        $result=app(FirebaseAppCheck::class)->assess($request->header('X-Firebase-AppCheck'));
        $request->attributes->set('firebase_app_check',$result);
        try {
            $key='aqer:app-check:'.now()->utc()->format('Y-m-d').':'.$result;
            Cache::add($key,0,now()->addDays(2));
            Cache::increment($key);
        } catch (\Throwable) {
            // Observability cannot stop a legacy client.
        }
        if ($mode==='require_proof' && $request->routeIs('app-check.verify') && $result!=='valid') {
            return response()->json(['code'=>'APP_CHECK_REQUIRED'],
                $result==='unavailable' ? 503 : 403)->header('Cache-Control','private, no-store');
        }
        return $next($request);
    }
}
