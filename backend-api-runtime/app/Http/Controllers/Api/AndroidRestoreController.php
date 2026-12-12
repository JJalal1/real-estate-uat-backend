<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\SerializesSessionUser;
use App\Models\User;
use App\Services\AndroidRestoreEligibility;
use App\Services\AndroidRestoreService;
use App\Services\ApiTokenService;
use App\Services\AuditLogService;
use App\Services\WebSessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AndroidRestoreController
{
    use SerializesSessionUser;

    public function __construct(private readonly AndroidRestoreService $restore) {}

    public function enrollmentOptions(Request $request): JsonResponse
    {
        $this->requireAvailable($request);

        return $this->privateResponse($this->restore->enrollmentOptions($request->user(), $this->bearerSession($request)));
    }

    public function enroll(Request $request): JsonResponse
    {
        $this->requireAvailable($request);
        $session = $this->bearerSession($request);
        $data = $this->payload($request);
        $revocation = $this->restore->enroll($request->user(), $session, $data['challenge_id'], $data['credential']);

        return $this->privateResponse(['registered' => true, 'revocation' => $revocation]);
    }

    public function verificationOptions(Request $request): JsonResponse
    {
        $this->requireAvailable($request);
        $this->requireGuest($request);

        return $this->privateResponse($this->restore->verificationOptions());
    }

    public function verify(Request $request, ApiTokenService $tokens, AuditLogService $audit): JsonResponse
    {
        $this->requireAvailable($request);
        $this->requireGuest($request);
        $data = $this->payload($request);
        $session = $this->restore->verify($data['challenge_id'], $data['credential'],
            function (User $user, string $fingerprint) use ($request, $tokens, $audit): array {
                $issued = $tokens->issue($user, $request, AndroidRestoreEligibility::TOKEN_NAME, $fingerprint);
                $audit->record($user, 'auth.android_restored', $user, [], $request, $user->id);

                return [
                    'user' => $this->userData($user),
                    'token' => $issued['plain_text_token'],
                    'expires_at' => $issued['expires_at'],
                ];
            });

        return $this->privateResponse($session);
    }

    public function revoke(Request $request): Response
    {
        abort_unless($request->isSecure(), 403, 'يلزم اتصال آمن لاستعادة الدخول.');
        $data = $request->validate([
            'revocation' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\.[a-f0-9]{64}\z/'],
        ]);
        $this->restore->revoke($data['revocation']);

        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    private function requireAvailable(Request $request): void
    {
        abort_unless($this->restore->enabled(), 404, '', ['Cache-Control' => 'private, no-store']);
        abort_unless($request->isSecure(), 403, 'يلزم اتصال آمن لاستعادة الدخول.');
    }

    private function bearerSession(Request $request): int
    {
        $session = $request->attributes->get('stage6_api_token_id');
        abort_unless($request->bearerToken() && $session !== null, 403, 'يلزم تسجيل الدخول في التطبيق.');

        return (int) $session;
    }

    private function requireGuest(Request $request): void
    {
        abort_if($request->headers->has('Authorization') || $request->cookies->has(WebSessionService::COOKIE_NAME),
            409, 'يوجد تسجيل دخول قائم.');
    }

    private function payload(Request $request): array
    {
        return $request->validate([
            'challenge_id' => ['required', 'uuid'],
            'credential' => ['required', 'string', 'max:16384'],
        ], [
            'challenge_id.*' => 'تعذرت استعادة تسجيل الدخول.',
            'credential.*' => 'تعذرت استعادة تسجيل الدخول.',
        ]);
    }

    private function privateResponse(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }
}
