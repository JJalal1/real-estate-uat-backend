<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\AndroidRestoreEligibility;
use App\Services\ApiTokenService;
use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

final class AndroidRestoreCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'aqari.example.test';
    private OpenSSLAsymmetricKey $key;
    private string $credentialId;
    private string $origin;
    private string $handle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->origin = 'android:apk-key-hash:'.$this->base64Url(hash('sha256', 'test-only-certificate', true));
        config([
            'android_restore.enabled' => true,
            'android_restore.rp_id' => self::HOST,
            'android_restore.origins' => [$this->origin],
        ]);
    }

    public function test_transfer_issues_a_fresh_session_and_consumes_the_credential_once(): void
    {
        $user = $this->activeUser();
        $existing = $this->enroll($user);
        $options = $this->postRestore('verification/options')->assertOk()->json('data');
        $signed = $this->assertion($options);
        $result = $this->postRestore('verification', $signed)->assertOk()->assertJsonPath('data.user.id', $user->id);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        $restored = $result->json('data.token');
        $this->assertNotSame($existing, $restored);
        $this->assertDatabaseHas('api_tokens', ['name' => AndroidRestoreEligibility::TOKEN_NAME, 'user_id' => $user->id]);
        $this->getJson('https://'.self::HOST.'/api/auth/me', ['Authorization' => 'Bearer '.$restored])->assertOk();
        $this->postRestore('verification', $signed)->assertUnprocessable();
        $newOptions = $this->postRestore('verification/options')->assertOk()->json('data');
        $this->postRestore('verification', $this->assertion($newOptions))->assertUnprocessable();
        $this->assertDatabaseCount('android_restore_credentials', 0);
    }

    public function test_verifier_requires_the_correct_signature_origin_handle_and_unexpired_challenge(): void
    {
        $this->enroll($this->activeUser());
        foreach ([
            ['origin' => 'https://'.self::HOST],
            ['origin' => 'android:apk-key-hash:'.str_repeat('x', 43)],
            ['wrongKey' => true],
            ['handle' => $this->base64Url(random_bytes(32))],
            ['present' => false],
        ] as $change) {
            $options = $this->postRestore('verification/options')->assertOk()->json('data');
            $this->postRestore('verification', $this->assertion($options, ...$change))->assertUnprocessable();
        }
        $options = $this->postRestore('verification/options')->assertOk()->json('data');
        $this->travel(121)->seconds();
        $this->postRestore('verification', $this->assertion($options))->assertUnprocessable();
        $this->assertDatabaseCount('api_tokens', 1);
        $this->assertDatabaseCount('android_restore_credentials', 1);
    }

    public function test_logout_and_erasure_revoke_keys_via_the_existing_session_lifecycle(): void
    {
        $user = $this->activeUser();
        $existing = $this->enroll($user);
        $options = $this->postRestore('verification/options')->assertOk()->json('data');
        $this->postJson('https://'.self::HOST.'/api/auth/logout', [], ['Authorization' => 'Bearer '.$existing])->assertOk();
        $this->assertDatabaseCount('android_restore_credentials', 0);
        $this->postRestore('verification', $this->assertion($options))->assertUnprocessable();

        $this->enroll($user);
        // Profile erasure deletes the API tokens by query, without model events.
        DB::table('api_tokens')->where('user_id', $user->id)->delete();
        $this->assertDatabaseCount('android_restore_credentials', 0);
    }

    public function test_queued_sign_out_can_revoke_only_its_public_key_even_with_the_feature_disabled(): void
    {
        $existing = $this->enroll($this->activeUser());
        $proof = $this->postRestore('enrollment/options', [], $existing)->assertOk()->json('data.revocation');
        $wrongProof = substr($proof, 0, 65).str_repeat('0', 64);
        $this->postRestore('revocation', ['revocation' => $wrongProof])->assertNoContent();
        $this->assertDatabaseCount('android_restore_credentials', 1);

        config(['android_restore.enabled' => false]);
        $this->postRestore('revocation', ['revocation' => $proof])->assertNoContent();
        $this->postRestore('revocation', ['revocation' => $proof])->assertNoContent();
        $this->assertDatabaseCount('android_restore_credentials', 0);
        $this->assertDatabaseCount('api_tokens', 1);
    }

    public function test_contact_change_and_staff_elevation_invalidate_existing_eligibility(): void
    {
        $user = $this->activeUser();
        $this->enroll($user);
        $user->forceFill(['email' => 'changed@example.test'])->save();
        $options = $this->postRestore('verification/options')->assertOk()->json('data');
        $this->postRestore('verification', $this->assertion($options))->assertUnprocessable();

        $this->enroll($user);
        $options = $this->postRestore('verification/options')->assertOk()->json('data');
        $token = $this->postRestore('verification', $this->assertion($options))->assertOk()->json('data.token');
        $user->roles()->attach(Role::query()->where('key', 'super_admin')->firstOrFail());
        $this->getJson('https://'.self::HOST.'/api/auth/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->assertDatabaseMissing('api_tokens', ['name' => AndroidRestoreEligibility::TOKEN_NAME]);
    }

    public function test_flags_transport_and_existing_sessions_gate_the_flow(): void
    {
        config(['android_restore.enabled' => false]);
        $this->postRestore('verification/options')->assertNotFound();
        config(['android_restore.enabled' => true]);
        $this->postJson('http://'.self::HOST.'/api/auth/android-restore/verification/options')->assertForbidden();

        $user = $this->activeUser();
        $current = app(ApiTokenService::class)->issue($user, Request::create('/'));
        $this->postRestore('verification/options', [], $current['plain_text_token'])->assertConflict();
        $this->postRestore('enrollment/options')->assertUnauthorized();

        $user->forceFill(['is_platform_owner' => true])->save();
        $this->postRestore('enrollment/options', [], $current['plain_text_token'])->assertOk()->assertJsonPath('data.eligible', false);
        config(['android_restore.origins' => ['https://'.self::HOST]]);
        $this->postRestore('verification/options')->assertNotFound();
    }

    private function enroll(User $user): string
    {
        $this->credentialId = random_bytes(32);
        $session = app(ApiTokenService::class)->issue($user, Request::create('/'))['plain_text_token'];
        $challenge = $this->postRestore('enrollment/options', [], $session)->assertOk()->json('data');
        $options = json_decode($challenge['options'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('required', $options['authenticatorSelection']['residentKey']);
        $this->assertSame([['type' => 'public-key', 'alg' => -7]], $options['pubKeyCredParams']);
        $this->assertStringNotContainsString($user->email, $challenge['options']);
        $this->handle = $options['user']['id'];
        $this->postRestore('enrollment', [
            'challenge_id' => $challenge['challenge_id'],
            'credential' => $this->registration($options),
        ], $session)->assertOk()->assertJsonPath('data.registered', true);
        $this->postRestore('enrollment/options', [], $session)->assertOk()->assertJsonPath('data.registered', true);

        return $session;
    }

    private function registration(array $options): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];
        $cose = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)));
        $authData = hash('sha256', self::HOST, true)."\x45".pack('N', 0).str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId)).$this->credentialId.(string) $cose;
        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData))
            ->add(TextStringObject::create('attStmt'), MapObject::create());

        return $this->credential([
            'clientDataJSON' => $this->base64Url($this->clientData($options, 'webauthn.create', $this->origin)),
            'attestationObject' => $this->base64Url((string) $attestation),
        ]);
    }

    private function assertion(array $challenge, ?string $origin = null, bool $wrongKey = false, ?string $handle = null, bool $present = true): array
    {
        $options = json_decode($challenge['options'], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('discouraged', $options['userVerification']);
        $client = $this->clientData($options, 'webauthn.get', $origin ?? $this->origin);
        // No user verification bit, matching silent native Restore Credentials.
        $authData = hash('sha256', self::HOST, true).($present ? "\x01" : "\x00").pack('N', 1);
        $key = $wrongKey ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']) : $this->key;
        openssl_sign($authData.hash('sha256', $client, true), $signature, $key, OPENSSL_ALGO_SHA256);

        return [
            'challenge_id' => $challenge['challenge_id'],
            'credential' => $this->credential([
                'clientDataJSON' => $this->base64Url($client),
                'authenticatorData' => $this->base64Url($authData),
                'signature' => $this->base64Url($signature),
                'userHandle' => $handle ?? $this->handle,
            ]),
        ];
    }

    private function credential(array $response): string
    {
        $id = $this->base64Url($this->credentialId);
        return json_encode(['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response], JSON_THROW_ON_ERROR);
    }

    private function clientData(array $options, string $type, string $origin): string
    {
        return json_encode(['type' => $type, 'challenge' => $options['challenge'], 'origin' => $origin], JSON_THROW_ON_ERROR);
    }

    private function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function activeUser(): User
    {
        return User::factory()->create(['account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now()]);
    }

    private function postRestore(string $path, array $data = [], ?string $token = null): TestResponse
    {
        return $this->postJson('https://'.self::HOST.'/api/auth/android-restore/'.$path, $data,
            $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }
}
