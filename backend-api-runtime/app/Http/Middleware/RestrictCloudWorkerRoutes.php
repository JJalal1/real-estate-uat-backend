<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictCloudWorkerRoutes
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('cloud_events.worker_only')) {
            $health = $request->isMethod('GET') && $request->is('api/health','up');
            $delivery = $request->isMethod('POST') && $request->is('api/internal/cloud-events');
            abort_unless($health || $delivery,404);
        }

        return $next($request);
    }
}
