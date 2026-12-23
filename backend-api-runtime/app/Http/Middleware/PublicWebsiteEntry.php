<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Laravel retains all existing authentication, CSRF and resource permissions. */
final class PublicWebsiteEntry
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('web_session.public_entry')) {
            abort_if($request->is('api/internal','api/internal/*','api/auth/beta-password','api/auth/beta-password/*'),404);
        }
        return $next($request);
    }
}
