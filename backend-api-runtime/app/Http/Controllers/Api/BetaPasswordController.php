<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WebSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Private website login while delivery of verification codes is deferred.
 * The deployment's authenticated ingress independently admits invited testers.
 */
final class BetaPasswordController extends Controller
{
    public function status(Request $request, WebSessionService $web): JsonResponse
    {
        $this->requireEnabled($request, $web);

        return response()->json(['data' => ['enabled' => true]])
            ->header('Cache-Control', 'private, no-store');
    }

    public function login(Request $request, WebSessionService $web, AuthController $auth): JsonResponse
    {
        $this->requireEnabled($request, $web, true);

        // Exactly the existing credential, restriction and audit checks.
        return $auth->login($request)->header('Cache-Control', 'private, no-store');
    }

    private function requireEnabled(Request $request, WebSessionService $web, bool $posting = false): void
    {
        abort_unless(app()->environment('production')
            && config('release.beta_password_login') === true
            && config('release.public_indexing') === false
            && $web->enabled()
            && $request->getSchemeAndHttpHost() === 'https://aqariye.com', 404);

        $web->requireTrustedRequest($request, requireOrigin: $posting);
    }
}
