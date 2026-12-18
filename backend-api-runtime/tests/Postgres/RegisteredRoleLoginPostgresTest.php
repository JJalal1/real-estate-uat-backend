<?php

namespace Tests\Postgres;

use App\Models\User;
use App\Models\VerificationChallenge;
use App\Services\AccessControlService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\Support\IsolatedAiPostgresTestCase;

class RegisteredRoleLoginPostgresTest extends IsolatedAiPostgresTestCase
{
    private int $registeredRole;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registeredRole = (int) $this->admin->table('public.roles')
            ->where('key', AccessControlService::ROLE_REGISTERED_USER)->soleValue('id');
        $role = $this->roles['api'];

        foreach (['users', 'roles', 'user_role', 'permissions', 'role_permission', 'user_permission_overrides',
            'support_moderation_actions', 'account_verification_profiles', 'verification_challenges'] as $table) {
            $this->admin->unprepared("GRANT SELECT ON public.$table TO $role");
            $this->admin->unprepared("CREATE POLICY {$role}_login_read ON public.$table FOR SELECT TO $role USING (true)");
        }
        $this->admin->unprepared("GRANT INSERT (user_id, role_id, assigned_by_user_id, created_at) ON public.user_role TO $role");
        $this->admin->unprepared("CREATE POLICY {$role}_registered_link ON public.user_role FOR INSERT TO $role
            WITH CHECK (role_id = {$this->registeredRole})");

        $this->admin->unprepared("GRANT UPDATE (account_status, phone_verified_at, last_login_at, updated_at) ON public.users TO $role");
        $this->admin->unprepared("CREATE POLICY {$role}_login_update ON public.users FOR UPDATE TO $role USING (true) WITH CHECK (true)");
        $this->admin->unprepared("GRANT UPDATE (attempts, consumed_at, updated_at) ON public.verification_challenges TO $role");
        $this->admin->unprepared("CREATE POLICY {$role}_otp_update ON public.verification_challenges FOR UPDATE TO $role USING (true) WITH CHECK (true)");
        foreach (['api_tokens', 'audit_logs'] as $table) {
            $this->admin->unprepared("GRANT SELECT (id), INSERT ON public.$table TO $role");
            $this->admin->unprepared("GRANT USAGE ON SEQUENCE public.{$table}_id_seq TO $role");
            $this->admin->unprepared("CREATE POLICY {$role}_login_returning ON public.$table FOR SELECT TO $role USING (true)");
            $this->admin->unprepared("CREATE POLICY {$role}_login_insert ON public.$table FOR INSERT TO $role WITH CHECK (true)");
        }
    }

    public function test_existing_registered_role_keeps_its_assignment_during_whatsapp_login(): void
    {
        $phone = '+12025550142';
        [$userId] = $this->account(['phone' => $phone]);
        $issuedCode = (string) random_int(100000, 999999);
        $this->insert('verification_challenges', ['user_id' => $userId, 'purpose' => VerificationChallenge::PURPOSE_PHONE,
            'destination' => $phone, 'code_hash' => Hash::make($issuedCode), 'expires_at' => now()->addMinutes(10)]);
        $this->registeredLink($this->admin, $userId)->insert(['user_id' => $userId, 'role_id' => $this->registeredRole,
            'assigned_by_user_id' => $userId, 'created_at' => '2025-06-10 12:30:00']);
        $original = $this->registeredLink($this->admin, $userId)->sole();

        $this->underRestrictedApi(function (Connection $connection) use ($userId, $phone, $issuedCode, $original): void {
            $this->postJson('/api/auth/whatsapp/verify', ['phone' => $phone, 'code' => $issuedCode])->assertOk()
                ->assertJsonPath('data.user.id', $userId)->assertJsonPath('data.user.roles', ['registered_user'])
                ->assertJsonStructure(['data' => ['token']]);
            $this->assertEquals($original, $this->registeredLink($connection, $userId)->sole());
        });
    }

    public function test_login_inserts_the_missing_registered_role_and_preserves_other_roles(): void
    {
        [$userId, $credentials] = $this->account();
        $supportRole = $this->admin->table('public.roles')->where('key', 'support_agent')->soleValue('id');
        $this->admin->table('public.user_role')->insert(['user_id' => $userId, 'role_id' => $supportRole]);
        $this->assertFalse($this->registeredLink($this->admin, $userId)->exists());

        $this->underRestrictedApi(function (Connection $connection) use ($userId, $credentials): void {
            $this->postJson('/api/auth/login', $credentials)->assertOk()->assertJsonPath('data.user.id', $userId)
                ->assertJsonPath('data.user.roles', ['registered_user', 'support_agent']);
            $link = $this->registeredLink($connection, $userId)->sole();
            $this->assertNull($link->assigned_by_user_id);
            $this->assertNotNull($link->created_at);
        });
    }

    public function test_repeated_login_does_not_rewrite_the_new_role_link(): void
    {
        [$userId, $credentials] = $this->account();

        $this->underRestrictedApi(function (Connection $connection) use ($userId, $credentials): void {
            $this->postJson('/api/auth/login', $credentials)->assertOk();
            $original = $this->registeredLink($connection, $userId)->sole();
            $this->travel(2)->minutes();
            $this->postJson('/api/auth/login', $credentials)->assertOk();
            $this->assertEquals($original, $this->registeredLink($connection, $userId)->sole());
        });
    }

    private function underRestrictedApi(Closure $request): void
    {
        $this->withoutExceptionHandling();
        $this->asRole('api', function (Connection $connection) use ($request): void {
            $this->assertTrue((bool) $connection->scalar("SELECT row_security_active('public.user_role')"));
            $this->assertFalse((bool) $connection->scalar("SELECT has_any_column_privilege('public.user_role','UPDATE')"));
            $connection->beginTransaction();
            try {
                $request($connection);
                Http::assertNothingSent();
            } finally {
                $connection->rollBack();
            }
        });
    }

    private function account(array $attributes = []): array
    {
        $email = $this->prefix.'@example.test';
        $password = bin2hex(random_bytes(16));
        $id = $this->insert('users', $attributes + ['name' => 'حساب اصطناعي لاختبار الدخول', 'email' => $email,
            'password' => Hash::make($password), 'account_status' => User::STATUS_ACTIVE, 'phone_verified_at' => now(),
            'profile_completed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return [(int) $id, ['login' => $email, 'password' => $password]];
    }

    private function registeredLink(Connection $connection, int $userId): Builder
    {
        return $connection->table('public.user_role')->where('user_id', $userId)->where('role_id', $this->registeredRole);
    }
}
