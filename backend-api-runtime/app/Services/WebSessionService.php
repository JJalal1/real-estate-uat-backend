<?php

namespace App\Services;

use App\Models\ApiToken;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Cookie;

final class WebSessionService
{
    public const COOKIE_NAME = '__Host-aqer_web_session';
    public const TOKEN_NAME = 'web-session';
    public const CSRF_HEADER = 'X-Aqer-CSRF-Token';
    public const METADATA_ATTRIBUTE = 'aqer_web_session_metadata';

    public static function parseOrigins(string $raw): array
    {
        $origins = [];
        foreach (explode(',', $raw) as $entry) {
            $origin = self::origin(trim($entry), false);
            if ($origin !== null) $origins[$origin] = true;
        }
        return array_keys($origins);
    }

    public function enabled(): bool
    {
        return (bool) config('web_session.enabled', false) && $this->origins() !== [];
    }

    public function hasCookie(Request $request): bool
    {
        return $this->enabled() && $request->cookies->has(self::COOKIE_NAME);
    }

    public function requireEnabled(): void
    {
        if (!$this->enabled()) $this->reject(404, 'WEB_SESSION_DISABLED', 'Web session is not enabled.');
    }

    public function requireTrustedRequest(Request $request, bool $requireOrigin = false): void
    {
        if (!$request->isSecure()) {
            $this->reject(403, 'WEB_SESSION_HTTPS_REQUIRED', 'A secure connection is required.');
        }

        // An explicitly bad Origin must not be rescued by a good Referer.
        $origin = $request->headers->has('Origin')
            ? self::origin((string) $request->header('Origin'), false)
            : ($requireOrigin ? null : self::origin((string) $request->header('Referer'), true));
        if ($origin === null || !in_array($origin, $this->origins(), true)) {
            $this->reject(403, 'WEB_SESSION_ORIGIN_REJECTED', 'The browser origin is not allowed.');
        }
        $sourceHost = (string) parse_url($origin, PHP_URL_HOST);
        $apiHost = strtolower($request->getHost());
        if ($request->header('Sec-Fetch-Site') === 'cross-site' || ! $this->firstParty($sourceHost, $apiHost)) {
            $this->reject(403, 'WEB_SESSION_ORIGIN_REJECTED', 'The browser origin is not allowed.');
        }
    }

    private function firstParty(string $source, string $apiHost): bool
    {
        if ($source === $apiHost) return true;
        $domain = strtolower(trim((string) config('web_session.site_domain')));
        if (!preg_match('/\A[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $domain)) return false;
        $belongs = static fn (string $host): bool => $host === $domain || str_ends_with($host, '.'.$domain);

        return $belongs($source) && $belongs($apiHost);
    }

    public function credential(Request $request): string
    {
        $this->requireTrustedRequest($request);
        $plain = $this->decryptCookie($request);
        if ($plain === '') return '';

        if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $provided = (string) $request->header(self::CSRF_HEADER, '');
            if (strlen($provided) !== 64 || !hash_equals($this->csrf($plain), $provided)) {
                $this->reject(419, 'WEB_SESSION_CSRF_INVALID', 'The browser session security check failed.');
            }
        }
        return $plain;
    }

    public function decryptCookie(Request $request): string
    {
        $encrypted = $request->cookie(self::COOKIE_NAME);
        if (!is_string($encrypted) || $encrypted === '' || strlen($encrypted) > 4096) return '';
        try {
            $plain = Crypt::decryptString($encrypted);
        } catch (DecryptException) {
            return '';
        }
        return preg_match('/\Are6_[A-Za-z0-9]{80}\z/', $plain) === 1 ? $plain : '';
    }

    public function metadata(string $plain, ApiToken $token): array
    {
        return [
            'transport' => 'http_only_cookie',
            'expires_at' => $token->expires_at?->toIso8601String(),
            'csrf_token' => $this->csrf($plain),
        ];
    }

    public function cookie(string $plain, ApiToken $token): Cookie
    {
        return Cookie::create(self::COOKIE_NAME)
            ->withValue(Crypt::encryptString($plain))
            ->withExpires($token->expires_at)
            ->withPath('/')
            ->withSecure(true)
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_STRICT);
    }

    public function retirePreviousCookie(Request $request, int $replacementId): void
    {
        $previous = $this->decryptCookie($request);
        if ($previous !== '') {
            ApiToken::query()->where('name', self::TOKEN_NAME)
                ->where('token_hash', hash('sha256', $previous))
                ->whereKeyNot($replacementId)->delete();
        }
    }

    private function csrf(string $plain): string
    {
        // Separate context plus a server key binds the proof to this exact
        // credential. A proof from account/session A cannot authorize cookie B.
        return hash_hmac('sha256', "aqer-web-session-csrf-v1\0".$plain, app('encrypter')->getKey());
    }

    private function origins(): array
    {
        $configured = config('web_session.origins', []);
        return is_array($configured) ? self::parseOrigins(implode(',', $configured)) : [];
    }

    private static function origin(string $value, bool $referer): ?string
    {
        if ($value === '' || preg_match('/[\x00-\x20\x7f,\\\\]/', $value)) return null;
        $parts = parse_url($value);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || !isset($parts['host'])) return null;
        if (!$referer && (isset($parts['path']) || isset($parts['query']) || isset($parts['fragment']))) return null;
        $host = strtolower($parts['host']);
        if (preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $host) !== 1) return null;
        $port = $parts['port'] ?? 443;
        if ($port < 1 || $port > 65535) return null;
        return 'https://'.$host.($port === 443 ? '' : ':'.$port);
    }

    private function reject(int $status, string $code, string $message): never
    {
        throw new HttpResponseException(response()->json(compact('code', 'message'), $status, [
            'Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache',
        ]));
    }
}
