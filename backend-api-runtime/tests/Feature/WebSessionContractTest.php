<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\ListingDocument;
use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\PropertySaiTerm;
use App\Models\Role;
use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\ApiTokenService;
use App\Services\ListingImageService;
use App\Services\WebSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class WebSessionContractTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'https://app.example.test';
    private const API = 'https://api.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfSecond());
        config([
            'web_session.enabled' => true,
            'web_session.origins' => [self::ORIGIN],
            'web_session.site_domain' => 'example.test',
            'background.reminders_via_scheduler' => true,
        ]);
    }

    public function test_cross_site_origins_cannot_mint_a_session_even_if_listed(): void
    {
        [, $bearer] = $this->account();
        config(['web_session.site_domain'=>null]);
        $this->bridge($bearer)->assertForbidden()->assertJsonPath('code','WEB_SESSION_ORIGIN_REJECTED');
    }

    public function test_disabled_candidate_preserves_bearer_authentication_and_issues_no_cookie(): void
    {
        [$user, $bearer] = $this->account();
        config(['web_session.enabled' => false]);

        $this->bridge($bearer)->assertNotFound()->assertJsonPath('code', 'WEB_SESSION_DISABLED')
            ->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', null, ['Authorization' => 'Bearer '.$bearer])
            ->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonMissingPath('data.web_session');
        $this->assertSame(0, ApiToken::query()->where('name', WebSessionService::TOKEN_NAME)->count());
    }

    public function test_empty_or_invalid_origin_configuration_cannot_enable_the_candidate(): void
    {
        [, $bearer] = $this->account();
        foreach ([[], ['*', 'http://app.example.test', 'https://*.example.test']] as $origins) {
            config(['web_session.origins' => $origins]);
            $this->bridge($bearer)->assertNotFound()->assertJsonPath('code', 'WEB_SESSION_DISABLED')
                ->assertHeaderMissing('Set-Cookie');
        }
        $this->assertSame(0, ApiToken::query()->where('name', WebSessionService::TOKEN_NAME)->count());
    }

    public function test_bridge_sets_an_encrypted_host_only_cookie_without_exposing_a_bearer(): void
    {
        [$user, $bearer] = $this->account();
        $response = $this->bridge($bearer)->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.web_session.transport', 'http_only_cookie')
            ->assertJsonMissingPath('data.token')->assertJsonMissingPath('data.access_token')
            ->assertJsonMissingPath('data.plain_text_token');
        $cookie = $this->responseCookie($response);
        $plain = Crypt::decryptString($cookie->getValue());

        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertNotSame($bearer, $plain);
        $this->assertStringNotContainsString($plain, $response->getContent());
        $this->assertStringNotContainsString($cookie->getValue(), $response->getContent());
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $response->json('data.web_session.csrf_token'));
        $this->assertDatabaseHas('api_tokens', [
            'user_id' => $user->id, 'name' => WebSessionService::TOKEN_NAME,
            'token_hash' => hash('sha256', $plain),
        ]);
        $this->assertPrivate($response);
        $this->assertSame(2, $user->apiTokens()->count());
    }

    public function test_bridge_caps_expiry_at_the_source_and_restore_never_renews_it(): void
    {
        [$user, $bearer] = $this->account();
        $expiry = now()->addMinutes(7);
        $user->apiTokens()->update(['expires_at' => $expiry]);
        $response = $this->bridge($bearer)->assertOk()
            ->assertJsonPath('data.web_session.expires_at', $expiry->toIso8601String());
        $cookie = $this->responseCookie($response);
        $this->assertSame($expiry->timestamp, $cookie->getExpiresTime());
        $this->travel(3)->minutes();

        $restore = $this->browser('GET', '/api/auth/me', $cookie->getValue())->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.web_session.expires_at', $expiry->toIso8601String())
            ->assertJsonPath('data.web_session.csrf_token', $response->json('data.web_session.csrf_token'))
            ->assertHeaderMissing('Set-Cookie');
        $this->assertPrivate($restore);
        $this->assertSame($expiry->timestamp, $user->apiTokens()->where('name', WebSessionService::TOKEN_NAME)->sole()->expires_at->timestamp);
    }

    public function test_bridge_requires_explicit_bearer_and_rejects_expired_source_tokens(): void
    {
        [$user, $bearer] = $this->account();
        $this->browser('POST', '/api/auth/web-session')->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $user->apiTokens()->update(['expires_at' => now()->subSecond()]);
        $this->bridge($bearer)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->assertSame(0, ApiToken::query()->where('name', WebSessionService::TOKEN_NAME)->count());
    }

    public function test_cookie_requests_require_tls_and_exact_trusted_origin_or_referer(): void
    {
        [, $bearer] = $this->account();
        $cookie = $this->responseCookie($this->bridge($bearer)->assertOk())->getValue();
        foreach ([self::ORIGIN.'.attacker.test', 'null', '*', 'http://app.example.test', self::ORIGIN.'/path'] as $origin) {
            $response = $this->browser('GET', '/api/auth/me', $cookie, [
                'Origin' => $origin, 'Referer' => self::ORIGIN.'/allowed-page',
            ])->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED')
                ->assertHeaderMissing('Set-Cookie');
            $this->assertPrivate($response);
        }
        $this->browser('GET', '/api/auth/me', $cookie, ['Origin' => null])
            ->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED');
        $this->browser('GET', '/api/auth/me', $cookie, ['Origin' => null, 'Referer' => self::ORIGIN.'/account?tab=mine'])
            ->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', 'http://api.example.test/api/auth/me', $cookie)
            ->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_HTTPS_REQUIRED')->assertHeaderMissing('Set-Cookie');
    }

    public function test_bridge_also_rejects_non_tls_or_foreign_origin_without_minting_tokens(): void
    {
        [$user, $bearer] = $this->account();
        $this->browser('POST', '/api/auth/web-session', null, [
            'Authorization' => 'Bearer '.$bearer, 'Origin' => null, 'Referer' => self::ORIGIN.'/login',
        ])->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED')->assertHeaderMissing('Set-Cookie');
        $this->browser('POST', '/api/auth/web-session', null, [
            'Authorization' => 'Bearer '.$bearer, 'Origin' => self::ORIGIN.'.attacker.test',
        ])->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_ORIGIN_REJECTED')->assertHeaderMissing('Set-Cookie');
        $this->browser('POST', 'http://api.example.test/api/auth/web-session', null, [
            'Authorization' => 'Bearer '.$bearer,
        ])->assertForbidden()->assertJsonPath('code', 'WEB_SESSION_HTTPS_REQUIRED')->assertHeaderMissing('Set-Cookie');
        $this->assertSame(1, $user->apiTokens()->count());
    }

    public function test_malformed_revoked_and_native_token_cookies_cannot_restore_a_session(): void
    {
        [$user, $bearer] = $this->account();
        $response = $this->bridge($bearer)->assertOk();
        $validCookie = $this->responseCookie($response)->getValue();
        foreach (['not-a-ciphertext', str_repeat('x', 4097), Crypt::encryptString($bearer), Crypt::encryptString('bad-format')] as $cookie) {
            $failure = $this->browser('GET', '/api/auth/me', $cookie)
                ->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
            $this->assertPrivate($failure);
        }
        $user->apiTokens()->where('name', WebSessionService::TOKEN_NAME)->delete();
        $this->browser('GET', '/api/auth/me', $validCookie)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', null, ['Authorization' => 'Bearer '.$bearer])->assertOk();
    }

    public function test_expired_cookie_is_revoked_without_a_deletion_cookie(): void
    {
        [$user, $bearer] = $this->account();
        $response = $this->bridge($bearer)->assertOk();
        $cookie = $this->responseCookie($response)->getValue();
        $user->apiTokens()->where('name', WebSessionService::TOKEN_NAME)->update(['expires_at' => now()->subSecond()]);

        $failure = $this->browser('GET', '/api/auth/me', $cookie)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->assertPrivate($failure);
        $this->assertSame(0, $user->apiTokens()->where('name', WebSessionService::TOKEN_NAME)->count());
        $this->assertSame(1, $user->apiTokens()->count());
    }

    public function test_all_cookie_write_verbs_require_header_csrf_even_in_the_testing_environment(): void
    {
        [$user, $bearer] = $this->account();
        $response = $this->bridge($bearer)->assertOk();
        $cookie = $this->responseCookie($response)->getValue();
        $csrf = $response->json('data.web_session.csrf_token');

        foreach ([['POST', '/api/notifications/read-all'], ['PUT', '/api/users/'.$user->id.'/messaging-block'],
            ['PATCH', '/api/comments/999'], ['DELETE', '/api/comments/999']] as [$method, $path]) {
            $failure = $this->browser($method, $path, $cookie, [], ['csrf_token' => $csrf])
                ->assertStatus(419)->assertJsonPath('code', 'WEB_SESSION_CSRF_INVALID')->assertHeaderMissing('Set-Cookie');
            $this->assertPrivate($failure);
        }
        $this->browser('POST', '/api/auth/logout', $cookie, [WebSessionService::CSRF_HEADER => str_repeat('0', 64)])
            ->assertStatus(419)->assertJsonPath('code', 'WEB_SESSION_CSRF_INVALID');
        $this->assertSame(2, $user->apiTokens()->count());
        $this->browser('POST', '/api/notifications/read-all', $cookie, [WebSessionService::CSRF_HEADER => $csrf])
            ->assertOk()->assertHeaderMissing('Set-Cookie');
    }

    public function test_explicit_authorization_takes_precedence_and_never_falls_back_to_cookie(): void
    {
        [$userA, $bearerA] = $this->account();
        [$userB, $bearerB] = $this->account();
        $cookieA = $this->responseCookie($this->bridge($bearerA)->assertOk())->getValue();

        $this->browser('GET', '/api/auth/me', $cookieA, ['Authorization' => 'Bearer '.$bearerB, 'Origin' => null])
            ->assertOk()->assertJsonPath('data.user.id', $userB->id)->assertJsonMissingPath('data.web_session');
        foreach (['Bearer incorrect', 'Basic invalid', 'Bearer '] as $authorization) {
            $this->browser('GET', '/api/auth/me', $cookieA, ['Authorization' => $authorization])
                ->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        }
        $this->browser('GET', '/api/auth/me', $cookieA)->assertOk()->assertJsonPath('data.user.id', $userA->id);
    }

    public function test_switching_account_retires_only_the_previous_web_token_and_old_csrf_cannot_log_out_new_account(): void
    {
        [$userA, $bearerA] = $this->account();
        [$userB, $bearerB] = $this->account();
        $loginA = $this->bridge($bearerA)->assertOk();
        $cookieA = $this->responseCookie($loginA)->getValue();
        $csrfA = $loginA->json('data.web_session.csrf_token');
        $loginB = $this->bridge($bearerB, $cookieA)->assertOk();
        $cookieB = $this->responseCookie($loginB)->getValue();
        $csrfB = $loginB->json('data.web_session.csrf_token');

        $this->assertSame(1, $userA->apiTokens()->count());
        $this->assertSame(2, $userB->apiTokens()->count());
        $this->assertNotSame($csrfA, $csrfB);
        $this->browser('POST', '/api/auth/logout', $cookieB, [WebSessionService::CSRF_HEADER => $csrfA])
            ->assertStatus(419)->assertHeaderMissing('Set-Cookie');
        // Responses for the old cookie cannot clear/overwrite the new browser session.
        $this->browser('GET', '/api/auth/me', $cookieA)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->browser('POST', '/api/auth/logout', $cookieA, [WebSessionService::CSRF_HEADER => $csrfA])
            ->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', $cookieB)->assertOk()->assertJsonPath('data.user.id', $userB->id);
        $logout = $this->browser('POST', '/api/auth/logout', $cookieB, [WebSessionService::CSRF_HEADER => $csrfB])
            ->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->assertPrivate($logout);
        $this->browser('GET', '/api/auth/me', $cookieB)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        foreach ([[$userA, $bearerA], [$userB, $bearerB]] as [$user, $bearer]) {
            $this->browser('GET', '/api/auth/me', null, ['Authorization' => 'Bearer '.$bearer])
                ->assertOk()->assertJsonPath('data.user.id', $user->id)->assertJsonMissingPath('data.web_session');
        }
    }

    public function test_logout_does_not_revoke_another_browser_session_for_the_same_user(): void
    {
        [$user, $bearer] = $this->account();
        $one = $this->bridge($bearer)->assertOk();
        $two = $this->bridge($bearer)->assertOk();
        $this->assertSame(3, $user->apiTokens()->count());
        $this->browser('POST', '/api/auth/logout', $this->responseCookie($one)->getValue(), [
            WebSessionService::CSRF_HEADER => $one->json('data.web_session.csrf_token'),
        ])->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', $this->responseCookie($two)->getValue())->assertOk();
        $this->assertSame(2, $user->apiTokens()->count());
    }

    public function test_existing_temporarily_restricted_cookie_can_read_status_and_logout_but_cannot_mint_or_write(): void
    {
        [$user, $bearer] = $this->account();
        [$actor] = $this->account();
        $login = $this->bridge($bearer)->assertOk();
        $cookie = $this->responseCookie($login)->getValue();
        $csrf = $login->json('data.web_session.csrf_token');
        $restriction = SupportModerationAction::query()->create([
            'actor_user_id' => $actor->id, 'user_id' => $user->id, 'scope' => 'account',
            'restriction_kind' => 'account_temporary', 'reason' => 'Synthetic moderation test',
            'expires_at' => now()->addDay(),
        ]);

        $this->browser('GET', '/api/auth/me', $cookie)->assertOk()
            ->assertJsonPath('data.user.temporary_account_suspension_id', $restriction->id)
            ->assertJsonPath('data.web_session.transport', 'http_only_cookie')->assertHeaderMissing('Set-Cookie');
        $this->browser('POST', '/api/properties', $cookie, [WebSessionService::CSRF_HEADER => $csrf])
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED')->assertHeaderMissing('Set-Cookie');
        $this->bridge($bearer, $cookie)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_MODERATED')
            ->assertHeaderMissing('Set-Cookie');
        $this->assertSame(2, $user->apiTokens()->count());
        $this->browser('POST', '/api/auth/logout', $cookie, [WebSessionService::CSRF_HEADER => $csrf])
            ->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->assertSame(1, $user->apiTokens()->count());
    }

    public function test_suspended_banned_and_deleted_accounts_keep_the_existing_authentication_rules(): void
    {
        foreach ([User::STATUS_SUSPENDED => 403, User::STATUS_BANNED => 403, User::STATUS_DELETED => 401] as $status => $http) {
            [$user, $bearer] = $this->account();
            $login = $this->bridge($bearer)->assertOk();
            $user->forceFill(['account_status' => $status])->save();
            $response = $this->browser('GET', '/api/auth/me', $this->responseCookie($login)->getValue())
                ->assertStatus($http)->assertHeaderMissing('Set-Cookie');
            $this->assertPrivate($response);
            $this->bridge($bearer)->assertStatus($http)->assertHeaderMissing('Set-Cookie');
        }
    }

    public function test_cookie_account_permissions_protect_private_properties_drafts_images_and_documents(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        config(['services.supabase_storage.enabled' => false]);
        [$owner, $bearerA] = $this->account();
        [, $bearerB] = $this->account();
        $loginA = $this->bridge($bearerA)->assertOk();
        $loginB = $this->bridge($bearerB)->assertOk();
        $cookieA = $this->responseCookie($loginA)->getValue();
        $cookieB = $this->responseCookie($loginB)->getValue();
        $csrfA = [WebSessionService::CSRF_HEADER => $loginA->json('data.web_session.csrf_token')];
        $csrfB = [WebSessionService::CSRF_HEADER => $loginB->json('data.web_session.csrf_token')];
        $property = $this->property($owner, false);
        $source = app(ListingImageService::class)->store(UploadedFile::fake()->image('private.jpg', 80, 60), 'listing-originals/session-test');
        $image = $property->images()->create(['path' => $source, 'sort_order' => 0, 'is_primary' => true]);
        $documentBytes = '%PDF-1.4 Synthetic private ownership fixture';
        $documentPath = 'proof-documents/session-test/ownership.pdf';
        Storage::disk('local')->put($documentPath, $documentBytes);
        $document = ListingDocument::query()->create([
            'property_id' => $property->id, 'uploaded_by_user_id' => $owner->id, 'kind' => 'ownership_proof',
            'path' => $documentPath, 'original_name' => 'ownership.pdf', 'mime_type' => 'application/pdf',
            'size_bytes' => strlen($documentBytes), 'created_at' => now(),
        ]);
        $draftPath = '/api/listing-editor-drafts/'.Str::uuid();
        $imageKey = (string) Str::uuid();
        $draftBody = ['property_id' => $property->id, 'expected_revision' => 0, 'payload' => [
            'draft_kind' => 'saved', 'type' => 'apartment', 'purpose' => 'sale',
            'media_version' => 1, 'image_order' => [$imageKey], 'fields' => ['title' => 'Private account draft'],
        ]];
        $this->browser('PUT', $draftPath, $cookieA, $csrfA, $draftBody)->assertOk()->assertJsonPath('data.revision', 1);
        $this->browser('POST', $draftPath.'/images/'.$imageKey, $cookieA, $csrfA, [
            'image' => UploadedFile::fake()->image('draft.jpg', 80, 60), 'expected_revision' => 1,
        ])->assertOk()->assertJsonPath('data.revision', 2);

        $paths = ['/api/properties/'.$property->id, '/api/property-media/'.$image->id,
            $draftPath, $draftPath.'/images/'.$imageKey, '/api/listing-documents/'.$document->id];
        foreach ($paths as $path) {
            $this->assertPrivate($this->browser('GET', $path, $cookieA)->assertOk()->assertHeaderMissing('Set-Cookie'));
            $this->browser('GET', $path, null, ['Authorization' => 'Bearer '.$bearerA])->assertOk();
        }
        // Restoring the same session and reopening a private document retains authorization.
        $this->browser('GET', '/api/auth/me', $cookieA)->assertOk();
        $this->browser('GET', '/api/listing-documents/'.$document->id, $cookieA)->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Set-Cookie');
        foreach (array_slice($paths, 0, 4) as $path) {
            $this->browser('GET', $path, $cookieB)->assertNotFound();
            $this->browser('GET', $path, null, ['Authorization' => 'Bearer '.$bearerB])->assertNotFound();
        }
        $this->browser('GET', '/api/listing-documents/'.$document->id, $cookieB)->assertForbidden();
        $this->browser('GET', '/api/listing-documents/'.$document->id)->assertUnauthorized();
        $this->browser('GET', '/api/properties/'.$property->id)->assertNotFound();
        $this->browser('GET', '/api/property-media/'.$image->id)->assertNotFound();
        $this->browser('GET', $draftPath)->assertUnauthorized();
        $this->browser('GET', $draftPath.'/images/'.$imageKey)->assertUnauthorized();
        $this->browser('PUT', $draftPath, $cookieB, $csrfB, array_replace($draftBody, ['expected_revision' => 2]))
            ->assertNotFound();
        $this->browser('DELETE', $draftPath.'/images/'.$imageKey, $cookieB, $csrfB, ['expected_revision' => 2])->assertNotFound();
        $this->browser('DELETE', '/api/properties/'.$property->id.'/proof-documents/'.$document->id, $cookieB, $csrfB)
            ->assertForbidden();
        $this->browser('PUT', $draftPath, null, [], $draftBody)->assertUnauthorized();
        $this->browser('GET', $draftPath, $cookieA)->assertOk()
            ->assertJsonPath('data.revision', 2)->assertJsonPath('data.payload.fields.title', 'Private account draft');
        $this->assertDatabaseHas('listing_documents', ['id' => $document->id, 'property_id' => $property->id]);
        Storage::disk('local')->assertExists($documentPath);
    }

    public function test_existing_payment_only_cookie_retains_its_precise_dues_permissions(): void
    {
        [$debtor, $bearer] = $this->account();
        [$buyer, $buyerBearer] = $this->account();
        $due = $this->acceptedReceivable($debtor, $bearer, $buyer, $buyerBearer);
        $login = $this->bridge($bearer)->assertOk();
        $cookie = $this->responseCookie($login)->getValue();
        $csrf = [WebSessionService::CSRF_HEADER => $login->json('data.web_session.csrf_token')];
        SupportModerationAction::query()->create([
            'actor_user_id' => $buyer->id, 'user_id' => $debtor->id, 'scope' => 'account',
            'restriction_kind' => 'debt_payment_only', 'reason' => 'Synthetic existing receivable restriction',
            'financial_receivable_id' => $due, 'expires_at' => now()->addDay(),
        ]);

        foreach ([[$cookie, []], [null, ['Authorization' => 'Bearer '.$bearer]]] as [$credential, $headers]) {
            $this->browser('GET', '/api/auth/me', $credential, $headers)->assertOk()
                ->assertJsonPath('data.user.payment_only_receivable_id', $due);
            $this->browser('GET', '/api/finance/account', $credential, $headers)->assertOk()
                ->assertJsonCount(1, 'data.receivables')->assertJsonPath('data.receivables.0.id', $due);
            $this->browser('GET', '/api/finance/receivables/'.$due, $credential, $headers)->assertOk()
                ->assertJsonPath('data.receivable.id', $due);
            $this->browser('GET', '/api/properties/mine/list', $credential, $headers)
                ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');
            $this->browser('GET', '/api/finance/receivables/'.($due + 1), $credential, $headers)
                ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');
        }
        // Correct CSRF reaches the existing payment validation; the cookie does
        // not grant a new financial operation or bypass its required method.
        $this->browser('POST', '/api/finance/receivables/'.$due.'/payments', $cookie, $csrf)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method_id');
        $this->browser('POST', '/api/properties', $cookie, $csrf)
            ->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');
        $replacement = $this->bridge($bearer, $cookie)->assertOk()
            ->assertJsonPath('data.user.payment_only_receivable_id', $due);
        $this->browser('GET', '/api/auth/me', $cookie)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $cookie = $this->responseCookie($replacement)->getValue();
        $csrf = [WebSessionService::CSRF_HEADER => $replacement->json('data.web_session.csrf_token')];
        $this->browser('POST', '/api/auth/logout', $cookie, $csrf)->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', $cookie)->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', null, ['Authorization' => 'Bearer '.$bearer])->assertOk();
    }

    public function test_fresh_payment_only_login_can_bridge_without_expanding_resource_permissions(): void
    {
        [$debtor, $oldBearer] = $this->account();
        [$buyer, $buyerBearer] = $this->account();
        $due = $this->acceptedReceivable($debtor, $oldBearer, $buyer, $buyerBearer);
        SupportModerationAction::query()->create([
            'actor_user_id' => $buyer->id, 'user_id' => $debtor->id, 'scope' => 'account',
            'restriction_kind' => 'debt_payment_only', 'reason' => 'Synthetic debt-only login fixture',
            'financial_receivable_id' => $due, 'expires_at' => now()->addDay(),
        ]);
        app(ApiTokenService::class)->revokeAll($debtor);

        // Exercise the existing login endpoint after the restriction and after
        // every prior session has expired/been revoked, not a pre-restriction cookie.
        $login = $this->browser('POST', '/api/auth/login', null, [], [
            'login' => $debtor->email, 'password' => 'password',
        ])->assertOk()->assertJsonPath('data.user.payment_only_receivable_id', $due);
        $bearer = $login->json('data.token');
        $this->assertNotEmpty($bearer);
        $bearerHeaders = ['Authorization' => 'Bearer '.$bearer];
        $this->browser('GET', '/api/finance/receivables/'.$due, null, $bearerHeaders)->assertOk();
        $session = $this->bridge($bearer)->assertOk()
            ->assertJsonPath('data.user.payment_only_receivable_id', $due)
            ->assertJsonPath('data.web_session.expires_at', $login->json('data.token_expires_at'))
            ->assertJsonMissingPath('data.token');
        $cookie = $this->responseCookie($session)->getValue();
        $csrf = [WebSessionService::CSRF_HEADER => $session->json('data.web_session.csrf_token')];

        $this->browser('GET', '/api/auth/me', $cookie)->assertOk()
            ->assertJsonPath('data.user.payment_only_receivable_id', $due)->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/finance/account', $cookie)->assertOk()
            ->assertJsonCount(1, 'data.receivables')->assertJsonPath('data.receivables.0.id', $due);
        $this->browser('GET', '/api/finance/receivables/'.$due, $cookie)->assertOk()
            ->assertJsonPath('data.receivable.id', $due);
        $this->browser('POST', '/api/finance/receivables/'.$due.'/payments', $cookie, $csrf)
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method_id');
        $this->browser('POST', '/api/finance/receivables/'.$due.'/payments', $cookie)->assertStatus(419);
        foreach ([['GET', '/api/properties/mine/list'], ['POST', '/api/properties'],
            ['GET', '/api/finance/receivables/'.($due + 1)],
            ['POST', '/api/finance/receivables/'.($due + 1).'/payments']] as [$method, $path]) {
            $this->browser($method, $path, $cookie, $csrf)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');
            $this->browser($method, $path, null, $bearerHeaders)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_PAYMENT_ONLY');
        }
        $this->browser('POST', '/api/auth/logout', $cookie, $csrf)->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->browser('GET', '/api/auth/me', $cookie)->assertUnauthorized();
        $this->browser('GET', '/api/auth/me', null, $bearerHeaders)->assertOk();
    }

    private function account(): array
    {
        $user = User::factory()->create([
            'phone' => '7'.random_int(10000000, 99999999),
            'phone_verified_at' => now(), 'profile_completed_at' => now(), 'account_status' => User::STATUS_ACTIVE,
        ]);
        $user->roles()->attach(Role::query()->where('key', 'registered_user')->value('id'), ['created_at' => now()]);
        $issued = app(ApiTokenService::class)->issue($user, Request::create('/synthetic-login', 'POST'), 'android');
        return [$user, $issued['plain_text_token']];
    }

    private function bridge(string $bearer, ?string $cookie = null): TestResponse
    {
        return $this->browser('POST', '/api/auth/web-session', $cookie, ['Authorization' => 'Bearer '.$bearer]);
    }

    private function browser(string $method, string $path, ?string $cookie = null, array $headers = [], array $body = []): TestResponse
    {
        // Use the real API pipeline, including our CSRF check, in testing too.
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        if ($cookie !== null) $this->withUnencryptedCookie(WebSessionService::COOKIE_NAME, $cookie);
        $this->withCredentials();
        $headers = array_filter(array_merge(['Origin' => self::ORIGIN], $headers), fn ($value) => $value !== null);
        $url = str_starts_with($path, 'http') ? $path : self::API.$path;
        if (($body['image'] ?? null) instanceof UploadedFile) {
            return $this->post($url, $body, ['Accept' => 'application/json'] + $headers);
        }
        return $this->json($method, $url, $body, $headers);
    }

    private function property(User $owner, bool $published): Property
    {
        $asset = PropertyAsset::query()->create([
            'created_by_user_id' => $owner->id, 'identity_hash' => hash('sha256', (string) Str::uuid()),
            'identity_version' => 1, 'property_type' => 'apartment', 'canonical_address' => 'Synthetic session fixture',
            'canonical_latitude' => 15.3694, 'canonical_longitude' => 44.1910, 'area_m2' => 120,
            'bedrooms' => 3, 'bathrooms' => 2, 'status' => 'active',
        ]);
        return Property::query()->create([
            'user_id' => $owner->id, 'property_asset_id' => $asset->id, 'title' => 'Synthetic session fixture',
            'description' => 'Synthetic session acceptance fixture', 'purpose' => 'sale', 'type' => 'apartment',
            'price' => 100_000_000, 'currency' => 'YER', 'area_m2' => 120, 'bedrooms' => 3, 'bathrooms' => 2,
            'address' => 'Synthetic session fixture', 'latitude' => 15.3694, 'longitude' => 44.1910,
            'status' => $published ? 'published' : 'draft', 'review_status' => $published ? 'approved' : 'draft',
            'published_at' => $published ? now() : null,
        ]);
    }

    private function acceptedReceivable(User $advertiser, string $sellerBearer, User $buyer, string $buyerBearer): int
    {
        // Reuse the established FinancialV1 acceptance flow to obtain a real
        // receivable. This flag only prepares the historical fixture locally.
        $previous = config('broker_experience.legacy_contract_creation');
        config(['broker_experience.legacy_contract_creation' => true]);
        try {
            $property = $this->property($advertiser, true);
            $term = PropertySaiTerm::query()->create([
                'property_id' => $property->id, 'version' => 1, 'advertiser_type' => 'owner', 'purpose' => 'sale',
                'source_mode' => 'owner_fixed', 'sai_rate_percent' => 1, 'payer' => 'seller',
                'calculation_basis' => 'final_sale_value', 'platform_share_percent' => 100, 'broker_share_percent' => 0,
                'platform_terms_status' => 'not_required', 'created_by_user_id' => $advertiser->id,
            ]);
            $property->forceFill(['current_sai_term_id' => $term->id])->save();
            $sellerHeaders = ['Authorization' => 'Bearer '.$sellerBearer];
            $buyerHeaders = ['Authorization' => 'Bearer '.$buyerBearer];
            $thread = $this->browser('POST', '/api/properties/'.$property->id.'/conversation', null, $buyerHeaders)
                ->assertCreated()->json('data.id');
            $agreement = $this->browser('POST', '/api/messages/threads/'.$thread.'/agreement', null, $buyerHeaders,
                ['agreed_amount' => 90_000_000, 'currency' => 'YER'])->assertCreated();
            $id = $agreement->json('data.id');
            $revision = ['revision_id' => $agreement->json('data.current_revision.id')];
            $this->browser('POST', '/api/agreements/'.$id.'/accept', null, $buyerHeaders, $revision)->assertOk();
            $this->browser('POST', '/api/agreements/'.$id.'/accept', null, $sellerHeaders, $revision)->assertOk();
            $confirm = '/api/finance/agreements/'.$id.'/direct-confirmation';
            $this->browser('POST', $confirm, null, $buyerHeaders, ['decision' => 'confirmed'])->assertOk();
            return (int) $this->browser('POST', $confirm, null, $sellerHeaders, ['decision' => 'confirmed'])
                ->assertOk()->json('data.receivable.id');
        } finally {
            config(['broker_experience.legacy_contract_creation' => $previous]);
        }
    }

    private function responseCookie(TestResponse $response): Cookie
    {
        $cookies = array_values(array_filter($response->headers->getCookies(),
            fn (Cookie $cookie) => $cookie->getName() === WebSessionService::COOKIE_NAME));
        $this->assertCount(1, $cookies);
        return $cookies[0];
    }

    private function assertPrivate(TestResponse $response): void
    {
        $control = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $control);
        $this->assertStringContainsString('no-store', $control);
        $this->assertContains('Cookie', $response->baseResponse->getVary());
    }
}
