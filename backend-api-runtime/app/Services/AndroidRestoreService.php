<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Cache\Repository;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Serializer\SerializerInterface;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\CredentialRecord;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final class AndroidRestoreService
{
    private const CHALLENGE_SECONDS = 120;
    private const TABLE = 'android_restore_credentials';
    private const FAILED = 'تعذرت استعادة تسجيل الدخول. يمكنك تسجيل الدخول بالطريقة المعتادة.';

    private ?SerializerInterface $serializer = null;

    public function enabled(): bool
    {
        $origins = config('android_restore.origins');
        if (!config('android_restore.enabled') || !is_array($origins) || $origins === []
            || !preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z][a-z0-9-]*\z/', $this->rpId())) {
            return false;
        }

        foreach ($origins as $origin) {
            if (!is_string($origin) || !preg_match('/\Aandroid:apk-key-hash:[A-Za-z0-9_-]{43}\z/', $origin)) {
                return false;
            }
        }

        return true;
    }

    public function enrollmentOptions(User $user, int $session): array
    {
        $token = $this->sourceToken($user, $session);
        $fingerprint = AndroidRestoreEligibility::fingerprint($user);
        if (!$token || $fingerprint === null) {
            return ['eligible' => false];
        }

        $registered = DB::table(self::TABLE)->where('api_token_id', $session)
            ->where('security_fingerprint', $this->bindConfiguration($fingerprint))->value('credential_hash');

        return $registered
            ? ['eligible' => true, 'registered' => true, 'revocation' => $this->revocation($registered, $session)]
            : $this->newChallenge($this->creationOptions(random_bytes(32), $user), $session, $fingerprint)
                + ['eligible' => true, 'registered' => false];
    }

    public function verificationOptions(): array
    {
        return $this->newChallenge(PublicKeyCredentialRequestOptions::create(
            random_bytes(32),
            $this->rpId(),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_DISCOURAGED,
            timeout: self::CHALLENGE_SECONDS * 1000,
        ), null);
    }

    public function enroll(User $user, int $session, string $id, string $response): string
    {
        $fingerprint = AndroidRestoreEligibility::fingerprint($user);
        abort_if($fingerprint === null, 403, self::FAILED);
        $options = $this->consume($id, $session, PublicKeyCredentialCreationOptions::class, $fingerprint);
        $credential = $this->parseResponse($response);
        abort_unless($credential->response instanceof AuthenticatorAttestationResponse
            && hash_equals($options->user->id, $this->userHandle($user)), 422, self::FAILED);

        try {
            $record = AuthenticatorAttestationResponseValidator::create($this->ceremonies()->creationCeremony())
                ->check($credential->response, $options, $this->rpId());
        } catch (\Exception|\TypeError|\ValueError) {
            abort(422, self::FAILED);
        }
        abort_unless(hash_equals($record->publicKeyCredentialId, $credential->rawId), 422, self::FAILED);

        $hash = hash('sha256', $record->publicKeyCredentialId);
        try {
            DB::transaction(function () use ($user, $session, $record, $fingerprint, $hash): void {
                $lockedUser = User::query()->lockForUpdate()->find($user->id);
                $token = $lockedUser ? $this->sourceToken($lockedUser, $session, lock: true) : null;
                abort_unless($token, 403, self::FAILED);
                $currentFingerprint = AndroidRestoreEligibility::fingerprint($lockedUser);
                abort_unless($currentFingerprint !== null && hash_equals($currentFingerprint, $fingerprint), 403, self::FAILED);

                DB::table(self::TABLE)->upsert([[
                    'api_token_id' => $session,
                    'credential_hash' => $hash,
                    'security_fingerprint' => $this->bindConfiguration($fingerprint),
                    'public_key_record' => $this->serializer()->serialize($record, 'json'),
                ]], ['api_token_id'], ['credential_hash', 'security_fingerprint', 'public_key_record']);
            });
        } catch (UniqueConstraintViolationException) {
            abort(422, self::FAILED);
        }

        return $this->revocation($hash, $session);
    }

    public function revoke(string $proof): void
    {
        $hash = substr($proof, 0, 64);
        $record = DB::table(self::TABLE)->where('credential_hash', $hash);
        $session = $record->value('api_token_id');
        if ($session !== null && hash_equals($this->revocation($hash, (int) $session), $proof)) {
            $record->where('api_token_id', $session)->delete();
        }
    }

    private function revocation(string $hash, int $session): string
    {
        // This proof can only remove one enrolled public key. It never authorizes a session.
        return $hash.'.'.hash_hmac('sha256', "android-restore-revocation/$session/$hash", (string) config('app.key'));
    }

    public function verify(string $id, string $response, \Closure $issueSession): array
    {
        $options = $this->consume($id, null, PublicKeyCredentialRequestOptions::class);
        $credential = $this->parseResponse($response);
        abort_unless($credential->response instanceof AuthenticatorAssertionResponse, 422, self::FAILED);
        $hash = hash('sha256', $credential->rawId);
        $session = DB::table(self::TABLE)->where('credential_hash', $hash)->value('api_token_id');
        $actor = $session ? ApiToken::query()->whereKey($session)->value('user_id') : null;
        abort_unless($actor, 422, self::FAILED);

        return DB::transaction(function () use ($credential, $options, $hash, $session, $actor, $issueSession): array {
            // Lock in the same order as issuance, expiry and account security updates.
            $user = User::query()->lockForUpdate()->find($actor);
            $token = $user ? $this->sourceToken($user, $session, lock: true) : null;
            $entry = $token ? DB::table(self::TABLE)->where('credential_hash', $hash)
                ->where('api_token_id', $session)->lockForUpdate()->first() : null;
            $fingerprint = $entry ? AndroidRestoreEligibility::fingerprint($user) : null;
            abort_unless($fingerprint !== null && hash_equals($entry->security_fingerprint,
                $this->bindConfiguration($fingerprint)), 422, self::FAILED);

            try {
                $record = $this->serializer()->deserialize($entry->public_key_record, CredentialRecord::class, 'json');
                AuthenticatorAssertionResponseValidator::create($this->ceremonies()->requestCeremony())
                    ->check($record, $credential->response, $options, $this->rpId(), null);
            } catch (\Exception|\TypeError|\ValueError) {
                abort(422, self::FAILED);
            }

            // The public key authorizes one successful transfer. No session material is restored from backup.
            DB::table(self::TABLE)->where('credential_hash', $hash)->delete();

            return $issueSession($user, $fingerprint);
        });
    }

    private function sourceToken(User $user, int $session, bool $lock = false): ?ApiToken
    {
        return $user->apiTokens()->whereKey($session)->where('name', '<>', WebSessionService::TOKEN_NAME)
            ->where('expires_at', '>', now())->when($lock, fn ($query) => $query->lockForUpdate())->first();
    }

    private function creationOptions(string $challenge, User $user): PublicKeyCredentialCreationOptions
    {
        return PublicKeyCredentialCreationOptions::create(
            PublicKeyCredentialRpEntity::create('Aqari', $this->rpId()),
            PublicKeyCredentialUserEntity::create('Aqari', $this->userHandle($user), 'Aqari'),
            $challenge,
            [PublicKeyCredentialParameters::createPk(-7)],
            AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            timeout: self::CHALLENGE_SECONDS * 1000,
        );
    }

    private function userHandle(User $user): string
    {
        return hash_hmac('sha256', 'android-restore-user/'.$user->id, (string) config('app.key'), true);
    }

    private function bindConfiguration(string $fingerprint): string
    {
        return hash('sha256', $fingerprint.'|'.$this->rpId().'|'.implode(',', config('android_restore.origins')));
    }

    private function newChallenge(
        PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options,
        ?int $session,
        ?string $fingerprint = null,
    ): array {
        $id = (string) Str::uuid();
        $json = $this->serializer()->serialize($options, 'json');
        $this->cache()->put('android-restore:'.$id, [
            'session' => $session,
            'configuration' => $this->bindConfiguration($fingerprint ?? 'challenge'),
            'options' => $json,
        ], self::CHALLENGE_SECONDS);

        return ['challenge_id' => $id, 'options' => $json];
    }

    private function consume(string $id, ?int $session, string $type, ?string $fingerprint = null): PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
    {
        $cache = $this->cache();
        $value = $cache->getStore()->lock('android-restore:consume:'.$id, self::CHALLENGE_SECONDS)
            ->get(fn () => $cache->pull('android-restore:'.$id));
        abort_unless(is_array($value) && $value['session'] === $session
            && hash_equals($value['configuration'], $this->bindConfiguration($fingerprint ?? 'challenge')), 422, self::FAILED);

        return $this->serializer()->deserialize($value['options'], $type, 'json');
    }

    private function cache(): Repository
    {
        // Shared by API replicas, including deployments whose default cache is per process.
        return Cache::store('database');
    }

    private function parseResponse(string $response): PublicKeyCredential
    {
        try {
            return $this->serializer()->deserialize($response, PublicKeyCredential::class, 'json');
        } catch (\Exception|\TypeError|\ValueError) {
            abort(422, self::FAILED);
        }
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(AttestationStatementSupportManager::create()))->create();
    }

    private function ceremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins(config('android_restore.origins'));

        return $factory;
    }

    private function rpId(): string
    {
        return (string) config('android_restore.rp_id');
    }
}
