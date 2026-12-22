<?php
namespace App\Http\Middleware;

use App\Services\InfrastructureReadScope;
use App\Services\WebSessionService;
use Closure;
use Illuminate\Http\Request;

final class EnsureInfrastructureReader
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('infrastructure.enabled'),404);
        $web=app(WebSessionService::class);
        abort_unless(!$request->headers->has('Authorization') && $web->hasCookie($request)
            && $request->attributes->has(WebSessionService::METADATA_ATTRIBUTE),403,'يلزم تسجيل دخول ويب مثبت.');
        $user=$request->user();
        abort_unless($user && $user->hasPermission('infrastructure.billing.read') &&
            ($user->isActive() || $request->attributes->get(InfrastructureReadScope::ATTRIBUTE)),403);
        if (config('infrastructure.iap_required')) {
            app(\App\Services\IapSignedIdentity::class)->subject($request->header('X-Goog-IAP-JWT-Assertion'));
        }
        abort_if(preg_match('/Android|iPhone|iPad|Mobile/i',(string)$request->userAgent())===1
            || $request->header('Sec-CH-UA-Mobile')==='?1',403,'هذه اللوحة لويب الإدارة على الكمبيوتر.');
        $response=$next($request);
        $response->headers->set('Cache-Control','private, no-store');
        $response->headers->set('Pragma','no-cache');
        $response->setVary('Cookie',false);
        return $response;
    }
}
