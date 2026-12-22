<?php
namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\InfrastructureInvitation;
use App\Models\User;
use App\Services\InfrastructureInvitations;
use App\Services\InfrastructureReadScope;
use App\Services\InfrastructureStore;
use App\Services\IapSignedIdentity;
use App\Services\StaffAccountProvisioner;
use App\Services\WebSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InfrastructureInvitationTest extends TestCase
{
    use RefreshDatabase;
    private const ORIGIN='https://app.example.test';
    private const SUBJECT='accounts.google.com:1234567890123';
    protected function setUp(): void
    {
        parent::setUp();Http::preventStrayRequests();
        config(['infrastructure.enabled'=>true,'web_session.enabled'=>true,'web_session.origins'=>[self::ORIGIN],
            'web_session.site_domain'=>'example.test','app.key'=>'base64:'.base64_encode(str_repeat('x',32))]);
        app(InfrastructureStore::class)->providers();
    }
    private function prepared(): User
    {
        $out=app(StaffAccountProvisioner::class)->prepare([['name'=>'Synthetic Owner','phone'=>'711123499','role'=>'owner']],true);
        return User::findOrFail($out[0]['id']);
    }
    private function accept(array $invite,string $subject=self::SUBJECT): array
    {
        return app(InfrastructureInvitations::class)->consume($invite['id'],$invite['secret'],$subject,Request::create(self::ORIGIN.'/api/admin/infrastructure/access/accept','POST'));
    }
    public function test_single_use_invitation_binds_owner_without_verifying_phone_or_email(): void
    {
        $user=$this->prepared();$invite=app(InfrastructureInvitations::class)->issue($user,self::SUBJECT,true);
        $stored=InfrastructureInvitation::firstOrFail();$this->assertNotSame($invite['secret'],$stored->token_hash);
        $accepted=$this->accept($invite);$this->assertArrayNotHasKey('error',$accepted);
        $user=$user->fresh();$this->assertTrue($user->is_platform_owner);$this->assertNull($user->phone_verified_at);$this->assertNull($user->email_verified_at);$this->assertFalse($user->isActive());
        $this->assertSame(InfrastructureReadScope::TOKEN_NAME,$accepted['token']->name);
        $this->assertSame('INVITATION_CONSUMED',$this->accept($invite)['code']);
        $this->assertStringNotContainsString($invite['secret'],json_encode(DB::table('audit_logs')->get()));
    }
    public function test_wrong_subject_attempts_are_persisted_and_locked(): void
    {
        $invite=app(InfrastructureInvitations::class)->issue($this->prepared(),self::SUBJECT,true);
        for($i=0;$i<5;$i++)$this->assertSame(403,$this->accept($invite,'accounts.google.com:999999999999')['error']);
        $this->assertSame(429,$this->accept($invite)['error']);$this->assertSame(0,User::where('is_platform_owner',true)->count());
    }
    public function test_expired_and_revoked_invitations_are_not_accepted(): void
    {
        $invite=app(InfrastructureInvitations::class)->issue($this->prepared(),self::SUBJECT,true);
        InfrastructureInvitation::whereKey($invite['id'])->update(['expires_at'=>now()->subSecond()]);
        $this->assertSame(410,$this->accept($invite)['error']);
        $new=app(InfrastructureInvitations::class)->issue(User::firstOrFail(),self::SUBJECT,true);
        app(InfrastructureInvitations::class)->revoke(InfrastructureInvitation::findOrFail($new['id']));
        $this->assertSame(403,$this->accept($new)['error']);
    }
    public function test_existing_owner_conflict_does_not_transfer_ownership(): void
    {
        $user=$this->prepared();$owner=User::factory()->create(['is_platform_owner'=>true]);
        $invite=app(InfrastructureInvitations::class)->issue($user,self::SUBJECT,true);
        $this->assertSame('PLATFORM_OWNER_CONFLICT',$this->accept($invite)['code']);$this->assertTrue($owner->fresh()->is_platform_owner);$this->assertFalse($user->fresh()->is_platform_owner);
    }
    public function test_limited_cookie_can_only_read_console_and_redacts_general_admin_capabilities(): void
    {
        $invite=app(InfrastructureInvitations::class)->issue($this->prepared(),self::SUBJECT,true);$result=$this->accept($invite);
        $cookie=app(WebSessionService::class)->cookie($result['plain'],$result['token'])->getValue();
        $this->withCredentials()->withUnencryptedCookie(WebSessionService::COOKIE_NAME,$cookie);
        $headers=['Origin'=>self::ORIGIN];
        $this->getJson(self::ORIGIN.'/api/admin/infrastructure',$headers)->assertOk();
        $this->getJson(self::ORIGIN.'/api/auth/me',$headers)->assertOk()->assertJsonPath('data.user.is_platform_owner',false)
            ->assertJsonPath('data.user.permissions',['infrastructure.billing.read'])->assertJsonPath('data.web_session.scope','infrastructure.read');
        $this->getJson(self::ORIGIN.'/api/admin/dashboard',$headers)->assertForbidden();
        $this->getJson(self::ORIGIN.'/api/listing-access',$headers)->assertForbidden();
        $this->postJson(self::ORIGIN.'/api/listing-editor-drafts/restart',[],['Origin'=>self::ORIGIN,WebSessionService::CSRF_HEADER=>app(WebSessionService::class)->metadata($result['plain'],$result['token'])['csrf_token']])->assertForbidden();
        $this->assertNull($result['user']->fresh()->phone_verified_at);
    }
    public function test_unsigned_iap_headers_cannot_accept_a_valid_invitation(): void
    {
        config(['infrastructure.iap_audience'=>'/projects/123456789/global/backendServices/987654321']);
        $invite=app(InfrastructureInvitations::class)->issue($this->prepared(),self::SUBJECT,true);
        $this->postJson(self::ORIGIN.'/api/admin/infrastructure/access/accept',$invite,['Origin'=>self::ORIGIN,
            'X-Goog-Authenticated-User-Id'=>self::SUBJECT])->assertUnauthorized()->assertHeaderMissing('Set-Cookie');
        $this->assertSame(0,ApiToken::count());
    }
    public function test_revoke_consumed_invitation_removes_its_session(): void
    {
        $invite=app(InfrastructureInvitations::class)->issue($this->prepared(),self::SUBJECT,true);$result=$this->accept($invite);
        app(InfrastructureInvitations::class)->revoke(InfrastructureInvitation::findOrFail($invite['id']));
        $this->assertNull(ApiToken::find($result['token']->id));
    }
}
