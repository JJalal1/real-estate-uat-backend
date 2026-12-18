<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Illuminate\Support\Facades\Route;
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

    public function test_allowed_browser_can_read_retry_and_request_id_headers_on_failed_responses(): void
    {
        $this->loadCorsConfig(self::ORIGIN);
        Route::get('/api/cors-acceptance/limited', fn () => response()->json([
            'message' => 'Please wait before retrying.',
        ], 429, ['Retry-After' => '37', 'Cache-Control' => 'private, no-store']));

        $response = $this->getJson('/api/cors-acceptance/limited', ['Origin' => self::ORIGIN]);

        $response->assertStatus(429)
            ->assertHeader('Retry-After', '37')
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
        $exposed = array_map('strtolower', array_map('trim', explode(',',
            (string) $response->headers->get('Access-Control-Expose-Headers'))));
        $this->assertContains('retry-after', $exposed);
        $this->assertContains('x-request-id', $exposed);
        $this->assertNotContains('set-cookie', $exposed);
        $this->assertNotContains('authorization', $exposed);
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_write_and_upload_preflights_preserve_the_exact_origin_policy(): void
    {
        $this->loadCorsConfig(self::ORIGIN);

        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $this->options('/api/listing-editor-drafts/acceptance', [], [
                'Origin' => self::ORIGIN,
                'Access-Control-Request-Method' => $method,
                'Access-Control-Request-Headers' => 'authorization,content-type',
            ])->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
                ->assertHeader('Access-Control-Allow-Methods', $method)
                ->assertHeader('Access-Control-Allow-Headers', 'authorization,content-type')
                ->assertHeaderMissing('Access-Control-Allow-Credentials');
        }

        $this->options('/api/listing-editor-drafts/acceptance', [], [
            'Origin' => self::ORIGIN.'.attacker.test',
            'Access-Control-Request-Method' => 'PUT',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ])->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_unauthorized_response_still_exposes_retry_contract_without_changing_authentication(): void
    {
        $this->loadCorsConfig(self::ORIGIN);

        $this->getJson('/api/auth/me', ['Origin' => self::ORIGIN])
            ->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Expose-Headers', 'Retry-After, X-Request-ID')
            ->assertHeaderMissing('Access-Control-Allow-Credentials');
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
