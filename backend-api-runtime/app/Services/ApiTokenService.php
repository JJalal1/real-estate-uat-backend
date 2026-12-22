<?php
namespace App\Services;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ApiTokenService
{
    public const TOKEN_TTL_DAYS = 30;

    public function issue(User $user, Request $request, string $name = 'android', ?string $restoreFingerprint = null): array
    {
        return DB::transaction(function () use ($user,$request,$name,$restoreFingerprint): array {
        $user=User::query()->whereKey($user->id)->lockForUpdate()->first();
        abort_if(!$user || in_array($user->account_status,[User::STATUS_SUSPENDED,User::STATUS_BANNED,User::STATUS_DELETED],true),403,'هذا الحساب غير متاح.');
        $restriction = $user->supportAccountRestriction();
        if ($restriction && !$user->paymentOnlyRestriction() && !$user->automaticAccountSuspension($restriction)) {
            $this->requireUnrestrictedAccount($user);
        }
        if ($name === AndroidRestoreEligibility::TOKEN_NAME) {
            abort_if($restoreFingerprint === null, 403);
        }
        $plain = 're6_'.Str::random(80);
        $expiresAt = now()->addDays(self::TOKEN_TTL_DAYS);

        $attributes = [
            'name'=>$name,
            'token_hash'=>hash('sha256',$plain),
            'token_prefix'=>substr($plain,0,12),
            'expires_at'=>$expiresAt,
            'ip_address'=>substr((string)$request->ip(),0,45),
            'user_agent'=>substr((string)$request->userAgent(),0,500),
        ];
        if ($restoreFingerprint !== null) {
            $attributes['restore_security_fingerprint'] = $restoreFingerprint;
        }
        $user->apiTokens()->create($attributes);

        return ['plain_text_token'=>$plain,'expires_at'=>$expiresAt->toIso8601String()];
        });
    }

    public function authenticate(Request $request, bool $required = true): ?User
    {
        $web = app(WebSessionService::class);
        // Any explicit Authorization header owns this request. Invalid bearer
        // credentials must never fall back to another account's browser cookie.
        $cookieAuthentication = !$request->headers->has('Authorization') && $web->hasCookie($request);
        $plain = $cookieAuthentication ? $web->credential($request) : trim((string)$request->bearerToken());
        if ($plain === '') {
            if ($required) throw new HttpException(401,'Authentication required.');
            return null;
        }

        $token = ApiToken::query()->with('user')
            ->where('token_hash',hash('sha256',$plain))->first();

        if (! $token || ! $token->user || ($cookieAuthentication && !in_array($token->name,[WebSessionService::TOKEN_NAME, InfrastructureReadScope::TOKEN_NAME],true))) {
            if ($required) throw new HttpException(401,'Invalid authentication token.');
            return null;
        }

        if ($token->expires_at !== null && $token->expires_at->isPast()) {
            $token->delete();
            if ($required) throw new HttpException(401,'Authentication token expired.');
            return null;
        }

        app(InfrastructureReadScope::class)->enforce($request,$token);
        $user = $token->user;
        if ($user->account_status === User::STATUS_DELETED) {
            $token->delete();
            if ($required) throw new HttpException(401,'Authentication token is no longer valid.');
            return null;
        }
        if ($token->name === AndroidRestoreEligibility::TOKEN_NAME) {
            $fingerprint = AndroidRestoreEligibility::fingerprint($user);
            if (!config('android_restore.enabled') || $fingerprint === null
                || !hash_equals((string) $token->restore_security_fingerprint, $fingerprint)) {
                $token->delete();
                if ($required) throw new HttpException(401, 'يلزم تسجيل الدخول مجددًا.');
                return null;
            }
        }
        if ($user->account_status === User::STATUS_SUSPENDED) {
            if ($required) throw new HttpException(403,'This account is suspended.');
            return null;
        }
        if ($user->account_status === User::STATUS_BANNED) {
            if ($required) throw new HttpException(403,'This account is banned.');
            return null;
        }

        if ($restriction = $user->supportAccountRestriction()) {
            if (!$required) return null;
            $suspension = $user->automaticAccountSuspension($restriction) ?? $restriction;
            if (!TemporaryAccountSuspension::allow($request, $user, $suspension)
                && !app(PaymentOnlyAccountAccess::class)->allows($request, $user)) {
                $this->requireUnrestrictedAccount($user);
            }
        }

        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinutes(5))) {
            $token->forceFill(['last_used_at'=>now()])->save();
        }

        $request->attributes->set('stage6_api_token_id',$token->id);
        if ($cookieAuthentication) {
            $request->attributes->set(WebSessionService::METADATA_ATTRIBUTE, $web->metadata($plain, $token));
        }
        $request->setUserResolver(fn () => $user);
        return $user;
    }

    public function requireUnrestrictedAccount(User $user): void
    {
        $restriction = $user->supportAccountRestriction();
        if (!$restriction) return;

        $paymentOnly = $user->paymentOnlyRestriction();
        if ($paymentOnly) {
            throw new HttpResponseException(response()->json([
                'code' => 'ACCOUNT_PAYMENT_ONLY',
                'message' => $paymentOnly->reason,
                'reason' => $paymentOnly->reason,
                'receivable_id' => $paymentOnly->financial_receivable_id,
            ], 403));
        }

        $until = $restriction->expires_at;
        $title = $until ? 'حسابك موقوف مؤقتًا حتى '.$until->copy()->setTimezone('Asia/Aden')->format('Y-m-d H:i') : 'حسابك محظور';
        throw new HttpResponseException(response()->json([
            'code' => 'ACCOUNT_MODERATED', 'message' => $title.".\n".$restriction->reason,
            'reason' => $restriction->reason, 'expires_at' => $until?->toIso8601String(),
            'scope' => $restriction->scope, 'notice_id' => $restriction->id,
        ], 403));
    }

    public function revokeCurrent(Request $request): void
    {
        $id = $request->attributes->get('stage6_api_token_id');
        if ($id !== null) ApiToken::query()->whereKey($id)->delete();
    }

    public function revokeAll(User $user): void { $user->apiTokens()->delete(); }
}
