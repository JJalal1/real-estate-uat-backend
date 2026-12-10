<?php

namespace Tests\Feature;

use App\Services\WebSessionService;
use Tests\TestCase;

class WebSessionCorsTest extends TestCase
{
    private const ORIGIN = 'https://app.example.test';
    private const URL = 'https://api.example.test/api/auth/me';

    public function test_cookie_cors_is_disabled_by_default_even_with_explicit_origins(): void
    {
        $this->loadConfig(null, self::ORIGIN);
        $this->assertFalse(app(WebSessionService::class)->enabled());
        $this->preflight(self::ORIGIN)->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    public function test_only_explicit_https_origins_enable_credential_cors(): void
    {
        $this->loadConfig(true, self::ORIGIN.', https://second.example.test');
        $this->assertTrue(app(WebSessionService::class)->enabled());

        foreach ([self::ORIGIN, 'https://second.example.test'] as $origin) {
            foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                $this->preflight($origin, $method)->assertNoContent()
                    ->assertHeader('Access-Control-Allow-Origin', $origin)
                    ->assertHeader('Access-Control-Allow-Credentials', 'true')
                    ->assertHeader('Access-Control-Allow-Methods', $method)
                    ->assertHeader('Access-Control-Allow-Headers', 'content-type,x-aqer-csrf-token');
            }
        }
        $this->getJson(self::URL, ['Origin' => self::ORIGIN])->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After, X-Request-ID')
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_cookie_mode_does_not_inherit_legacy_wildcards_or_other_legacy_origins(): void
    {
        $this->loadConfig(true, self::ORIGIN, 'https://old.example.test, *');
        foreach ([self::ORIGIN.'.attacker.test', 'https://old.example.test', 'https://foreign.example.test', 'null'] as $origin) {
            $this->preflight($origin)->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');
            $this->getJson(self::URL, ['Origin' => $origin])->assertUnauthorized()
                ->assertHeaderMissing('Access-Control-Allow-Origin')->assertHeaderMissing('Set-Cookie');
        }
    }

    public function test_empty_wildcard_http_and_malformed_origins_fail_closed_for_cookie_mode(): void
    {
        foreach (['', '*', 'http://app.example.test', 'https://*.example.test',
            'https://app.example.test/', 'https://user:password@app.example.test',
            'https://app.example.test?query=1', 'https://app.example.test#fragment',
            'https://app.example.test:99999'] as $raw) {
            $this->loadConfig(true, $raw);
            $this->assertFalse(app(WebSessionService::class)->enabled());
            $this->preflight(self::ORIGIN)->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Credentials');
        }
    }

    public function test_origin_parser_normalizes_only_equivalent_https_origins_and_deduplicates(): void
    {
        $this->assertSame([self::ORIGIN, 'https://app.example.test:8443'], WebSessionService::parseOrigins(
            ' https://APP.example.test:443, '.self::ORIGIN.', https://app.example.test:8443, '.
            'https://app.example.test.attacker.test/path, https://app.example.test\\@attacker.test'
        ));
    }

    private function preflight(string $origin, string $method = 'GET')
    {
        return $this->options(self::URL, [], [
            'Origin' => $origin,
            'Access-Control-Request-Method' => $method,
            'Access-Control-Request-Headers' => 'content-type,x-aqer-csrf-token',
        ]);
    }

    private function loadConfig(?bool $enabled, string $origins, ?string $legacy = null): void
    {
        $values = ['AQER_WEB_SESSION_ENABLED' => $enabled === null ? null : ($enabled ? 'true' : 'false'),
            'AQER_WEB_SESSION_ORIGINS' => $origins, 'AQER_WEB_ORIGINS' => $legacy];
        $previous = [];
        foreach ($values as $key => $value) {
            // CI may set these flags externally. Scope all three environment
            // adapters rather than relying on an immutable dotenv writer.
            $previous[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            if ($value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv($key.'='.$value);
                $_ENV[$key] = $_SERVER[$key] = $value;
            }
        }
        try {
            config(['web_session' => require config_path('web_session.php'),
                'cors' => require config_path('cors.php')]);
        } finally {
            foreach ($previous as $key => [$process, $environment, $server]) {
                $process === false ? putenv($key) : putenv($key.'='.$process);
                if ($environment === null) unset($_ENV[$key]); else $_ENV[$key] = $environment;
                if ($server === null) unset($_SERVER[$key]); else $_SERVER[$key] = $server;
            }
        }
    }
}
