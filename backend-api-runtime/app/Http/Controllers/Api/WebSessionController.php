<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\WebSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WebSessionController extends Controller
{
    public function store(Request $request, ApiTokenService $tokens, WebSessionService $web): JsonResponse
    {
        $web->requireEnabled();
        $web->requireTrustedRequest($request, requireOrigin: true);
        abort_unless($request->headers->has('Authorization') && trim((string) $request->bearerToken()) !== '',
            401, 'An explicit bearer login is required.');
        $user = $tokens->authenticate($request);

        return DB::transaction(function () use ($request, $tokens, $web, $user): JsonResponse {
            // Match the existing issuance/erasure lock order: user before token.
            abort_unless(User::query()->whereKey($user->id)->lockForUpdate()->first(),
                401, 'The account is no longer available.');
            // Recheck after authentication: a revoked/expired source cannot mint
            // a replacement while the browser bridge is being completed.
            $source = ApiToken::query()->whereKey($request->attributes->get('stage6_api_token_id'))
                ->where('user_id', $user->id)->lockForUpdate()->first();
            abort_unless($source && ($source->expires_at === null || $source->expires_at->isFuture()),
                401, 'The source login is no longer valid.');

            $issued = $tokens->issue($user, $request, WebSessionService::TOKEN_NAME);
            $token = ApiToken::query()->where('token_hash', hash('sha256', $issued['plain_text_token']))->firstOrFail();
            if ($source->expires_at !== null && $source->expires_at->lt($token->expires_at)) {
                $token->forceFill(['expires_at' => $source->expires_at])->save();
            }
            $web->retirePreviousCookie($request, (int) $token->id);

            // Reuse the existing account projection. The web response never
            // returns the new bearer credential or the encrypted cookie value.
            $response = app(AuthController::class)->me($request);
            $data = $response->getData(true);
            $data['data']['web_session'] = $web->metadata($issued['plain_text_token'], $token);
            $response->setData($data);
            $response->headers->setCookie($web->cookie($issued['plain_text_token'], $token));
            return $response;
        });
    }
}
