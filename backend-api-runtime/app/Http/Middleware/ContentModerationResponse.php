<?php

namespace App\Http\Middleware;

use App\Services\ContentModeration\ContentModerationWriteService;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Completes explicitly prepared receipts after business transactions finish. */
final class ContentModerationResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        try { $response = $next($request); }
        catch (HttpResponseException $exception) {
            $response = $exception->getResponse();
            if ($response instanceof JsonResponse) app(ContentModerationWriteService::class)->finish($request, $response);
            throw $exception;
        }
        if ($response instanceof JsonResponse) app(ContentModerationWriteService::class)->finish($request, $response);
        return $response;
    }
}
