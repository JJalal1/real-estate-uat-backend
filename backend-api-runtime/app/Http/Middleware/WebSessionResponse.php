<?php

namespace App\Http\Middleware;

use App\Services\WebSessionService;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WebSessionResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$request->is('api/*')) return $response;
        $web = app(WebSessionService::class);
        if (!$request->is('api/auth/web-session') && !$web->hasCookie($request)) return $response;

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Pragma', 'no-cache');
        $response->setVary('Cookie', false);

        $metadata = $request->attributes->get(WebSessionService::METADATA_ATTRIBUTE);
        if ($request->routeIs('auth.me') && $metadata !== null
            && $response instanceof JsonResponse && $response->getStatusCode() === 200) {
            $data = $response->getData(true);
            if ($request->attributes->get(\App\Services\InfrastructureReadScope::ATTRIBUTE)) {
                $data['data']['user']['is_platform_owner']=false;
                $data['data']['user']['roles']=['infrastructure_reader'];
                $data['data']['user']['permissions']=['infrastructure.billing.read'];
                $metadata['scope']='infrastructure.read';
            }
            $data['data']['web_session'] = $metadata;
            $response->setData($data);
        }

        // No refresh or deletion cookie here, including 401/403/logout. A late
        // response for session A must never overwrite the browser's session B.
        return $response;
    }
}
