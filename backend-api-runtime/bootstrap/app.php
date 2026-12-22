<?php
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\FastRenderHealthProbe;
use App\Http\Middleware\RequestObservability;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->prefix('api')->group(base_path('routes/phase5.php'));
            Route::middleware('api')->prefix('api')->group(base_path('routes/broker_experience.php'));
            Route::middleware('api')->prefix('api')->group(base_path('routes/financial_v1.php'));
            Route::middleware('api')->prefix('api')->group(base_path('routes/content_moderation.php'));
            Route::middleware('api')->prefix('api')->group(base_path('routes/infrastructure.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Render terminates TLS before forwarding to Apache. Trust only the
        // original scheme; forwarded client IP/host/port remain untrusted.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO);
        $middleware->prepend(FastRenderHealthProbe::class);
        $middleware->prepend(\App\Http\Middleware\PublicWebsiteEntry::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\CanonicalGovernorate::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\ContentModerationResponse::class);
        $middleware->append(\App\Http\Middleware\RestrictCloudWorkerRoutes::class);
        $middleware->append(RequestObservability::class);
        $middleware->append(\App\Http\Middleware\WebSessionResponse::class);
        $middleware->append(\App\Http\Middleware\RefreshBrokerAvailability::class);
        $middleware->alias([
            'auth.api' => AuthenticateApiToken::class,
            'account.active' => EnsureAccountActive::class,
            'permission' => EnsurePermission::class,
            'ugc.accepted' => \App\Http\Middleware\RequireUgcPolicy::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*'));
    })->create();
