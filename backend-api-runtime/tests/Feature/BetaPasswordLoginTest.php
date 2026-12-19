<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use App\Services\WebSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class BetaPasswordLoginTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = 'https://aqariye.com';
    private const PATH = self::ROOT.'/api/auth/beta-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance('env', 'production');
        config([
            'release.beta_password_login' => true,
            'release.public_indexing' => false,
            'web_session.enabled' => true,
            'web_session.origins' => [self::ROOT],
            'web_session.site_domain' => 'aqariye.com',
            'background.reminders_via_scheduler' => true,
        ]);
    }

    public function test_flag_and_nonpublic_environment_gate_both_methods(): void
    {
        foreach ([
            ['release.beta_password_login' => false],
            ['release.public_indexing' => true],
            ['web_session.enabled' => false],
        ] as $setting) {
            $before = config(array_key_first($setting));
            config($setting);
            $this->getJson(self::PATH, ['Referer' => self::ROOT.'/'])->assertNotFound();
            $this->postJson(self::PATH, [], ['Origin' => self::ROOT])->assertNotFound();
            config([array_key_first($setting) => $before]);
        }
        $this->app->instance('env', 'testing');
        $this->postJson(self::PATH, [], ['Origin' => self::ROOT])->assertNotFound();
        $this->assertSame(0, ApiToken::query()->count());
    }

    public function test_password_endpoint_requires_exact_secure_host_and_same_origin(): void
    {
        $this->getJson(self::PATH, ['Referer' => self::ROOT.'/'])->assertOk()
            ->assertJsonPath('data.enabled', true);
        $this->getJson('https://www.aqariye.com/api/auth/beta-password', ['Origin' => self::ROOT])->assertNotFound();
        $this->postJson('http://aqariye.com/api/auth/beta-password', [], ['Origin' => self::ROOT])->assertNotFound();
        $this->postJson(self::PATH, [], ['Origin' => 'https://other.example.test'])
            ->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED');
        $this->postJson(self::PATH, [], ['Referer' => self::ROOT.'/'])
            ->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED');
        $this->postJson(self::PATH, [], ['Origin' => self::ROOT, 'Sec-Fetch-Site' => 'cross-site'])
            ->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED');
        $this->assertSame(0, ApiToken::query()->count());
    }

    public function test_existing_password_checks_and_cookie_bridge_for_allocated_account(): void
    {
        $user = User::factory()->create([
            'account_status' => User::STATUS_ACTIVE,
            'phone_verified_at' => now(), 'profile_completed_at' => now(),
        ]);
        $input = ['login' => $user->email, 'password' => 'password'];
        $this->postJson(self::PATH, array_replace($input, ['password'=>'wrong']), ['Origin'=>self::ROOT])
            ->assertUnprocessable();
        $this->assertSame(0, ApiToken::query()->count());
        $login = $this->postJson(self::PATH, $input, ['Origin'=>self::ROOT])->assertOk()
            ->assertJsonPath('data.user.id', $user->id)->assertHeaderMissing('Set-Cookie');
        $this->assertStringContainsString('no-store', $login->headers->get('Cache-Control'));
        $bearer = $login->json('data.token');
        $this->assertNotEmpty($bearer);
        $session = $this->postJson(self::ROOT.'/api/auth/web-session', [], [
            'Origin'=>self::ROOT, 'Authorization'=>'Bearer '.$bearer,
        ])->assertOk()->assertJsonMissingPath('data.token')
            ->assertJsonPath('data.web_session.transport', 'http_only_cookie');
        $cookie = collect($session->headers->getCookies())->firstWhere(
            fn ($cookie) => $cookie->getName() === WebSessionService::COOKIE_NAME);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertNull($cookie->getDomain());
        $this->assertStringNotContainsString($bearer, $session->getContent());
    }
}
