<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

class WebCorsTest extends TestCase
{
    private const ORIGIN = 'https://aqer.example.test';

    public function test_site_origin_can_preflight_a_bearer_token_and_can_read_unauthorized_responses(): void
    {
        $this->loadCorsConfig(self::ORIGIN);

        $this->options('/api/auth/me', [], [
            'Origin' => self::ORIGIN,
            'Access-Control-Request-Method' => 'GET',
            'Access-Control-Request-Headers' => 'authorization',
        ])->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Allow-Headers', 'authorization')
            ->assertHeader('Access-Control-Allow-Methods', 'GET')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');

        $this->getJson('/api/auth/me', ['Origin' => self::ORIGIN])
            ->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);
    }

    public function test_foreign_origins_fail_preflight_and_mobile_requests_keep_their_api_response(): void
    {
        $this->loadCorsConfig(self::ORIGIN);
        $lookalike = self::ORIGIN.'.example.com';

        $this->options('/api/auth/me', [], [
            'Origin' => $lookalike,
            'Access-Control-Request-Method' => 'GET',
        ])->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->getJson('/api/auth/me', ['Origin' => $lookalike])
            ->assertUnauthorized()
            ->assertHeaderMissing('Access-Control-Allow-Origin');

        $this->getJson('/api/auth/me')
            ->assertUnauthorized()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_a_wildcard_in_the_allowlist_cannot_enable_all_origins(): void
    {
        $this->loadCorsConfig('*, http://aqer.example.test, https://*.example.test');

        $this->getJson('/api/auth/me', ['Origin' => self::ORIGIN])
            ->assertUnauthorized()
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_deployments_without_the_allowlist_keep_the_framework_default(): void
    {
        $this->loadCorsConfig(null);

        $this->options('/api/auth/me', [], [
            'Origin' => self::ORIGIN,
            'Access-Control-Request-Method' => 'GET',
        ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    private function loadCorsConfig(?string $origins): void
    {
        $env = Env::getRepository();
        $previous = $env->get('AQER_WEB_ORIGINS');

        try {
            if ($origins === null) {
                $env->clear('AQER_WEB_ORIGINS');
            } else {
                $env->set('AQER_WEB_ORIGINS', $origins);
            }

            config(['cors' => require config_path('cors.php')]);
        } finally {
            if ($previous === null) {
                $env->clear('AQER_WEB_ORIGINS');
            } else {
                $env->set('AQER_WEB_ORIGINS', $previous);
            }
        }
    }
}
