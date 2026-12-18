<?php

namespace App\Http\Middleware;

use App\Services\UgcPolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RequireUgcPolicy
{
    public function __construct(private readonly UgcPolicy $policy) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->policy->requireAcceptance($request->user(), $request->header(UgcPolicy::CLIENT_HEADER) === '1');

        return $next($request);
    }
}
