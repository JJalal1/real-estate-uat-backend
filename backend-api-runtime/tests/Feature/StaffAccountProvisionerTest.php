<?php
namespace Tests\Feature;

use App\Models\User;
use App\Models\Role;
use App\Services\ApiTokenService;
use App\Services\StaffAccountProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class StaffAccountProvisionerTest extends TestCase
{
    use RefreshDatabase;
    private function input(): array
    {
        return array_map(fn($i)=>['name'=>'Synthetic Staff '.$i,'phone'=>'71112340'.$i,'role'=>$i===0?'owner':'support_agent'],range(0,4));
    }
    public function test_dry_run_has_no_writes_and_apply_is_idempotent_without_channel_proof(): void
    {
        $service=app(StaffAccountProvisioner::class);$service->prepare($this->input());$this->assertSame(0,User::count());
        $first=$service->prepare($this->input(),true);$second=$service->prepare($this->input(),true);
        $this->assertSame(array_column($first,'id'),array_column($second,'id'));$this->assertSame(5,User::count());
        $this->assertSame(0,User::where('is_platform_owner',true)->count());
        foreach(User::all() as $u){$this->assertNull($u->phone_verified_at);$this->assertNull($u->email_verified_at);$this->assertFalse($u->isActive());$this->assertStringEndsWith('@phone.local.invalid',$u->email);}
        $this->assertSame(9,\DB::table('user_role')->count());$this->assertSame(0,\DB::table('support_team_members')->count());
    }
    public function test_equivalent_phone_conflict_is_not_reused_or_promoted(): void
    {
        User::factory()->create(['phone'=>'711123401']);User::factory()->create(['phone'=>'+967711123401']);
        $result=app(StaffAccountProvisioner::class)->prepare([$this->input()[1]],true);
        $this->assertSame('conflict_equivalent_numbers',$result[0]['status']);$this->assertSame(0,\DB::table('user_role')->count());
    }
    public function test_existing_owner_is_not_demoted_and_other_records_continue(): void
    {
        $owner=User::factory()->create(['is_platform_owner'=>true]);
        $result=app(StaffAccountProvisioner::class)->prepare($this->input(),true);
        $this->assertSame('conflict_existing_owner',$result[0]['status']);$this->assertTrue($owner->fresh()->is_platform_owner);$this->assertSame(5,User::count());
    }
    public function test_different_identity_or_unproven_existing_record_is_not_granted_support(): void
    {
        User::factory()->create(['phone'=>'711123401','name'=>'Different synthetic person','phone_verified_at'=>null]);
        $result=app(StaffAccountProvisioner::class)->prepare([$this->input()[1]],true);
        $this->assertSame('conflict_identity_unproved',$result[0]['status']);
    }
    public function test_prepared_support_can_return_after_official_email_verification_without_a_new_record(): void
    {
        $service=app(StaffAccountProvisioner::class);$first=$service->prepare([$this->input()[1]],true)[0];
        User::findOrFail($first['id'])->forceFill(['email'=>'verified-staff@example.test','email_verified_at'=>now(),'account_status'=>'active'])->save();
        $again=$service->prepare([$this->input()[1]],true)[0];
        $this->assertSame($first['id'],$again['id']);$this->assertSame('activation_verified',$again['status']);
        $this->assertFalse($again['phone_verified']);$this->assertTrue($again['email_verified']);
        $this->assertSame(1,User::count());
    }
    public function test_verified_support_uses_same_id_roles_on_web_android_and_ios_after_activation(): void
    {
        $record=app(StaffAccountProvisioner::class)->prepare([$this->input()[1]],true)[0];
        $u=User::findOrFail($record['id']);$u->forceFill(['phone_verified_at'=>now(),'account_status'=>'active'])->save();
        foreach(['web-session','android','ios'] as $channel){
            $token=app(ApiTokenService::class)->issue($u->fresh(),Request::create('https://app.example.test'),$channel)['plain_text_token'];
            $response=$this->getJson('/api/auth/me',['Authorization'=>'Bearer '.$token])->assertOk()->assertJsonPath('data.user.id',$u->id);
            $this->assertContains('support_agent',$response->json('data.user.roles'));
        }
        app(\App\Services\SupportTeamRoutingService::class)->ensureSupportAgent($u->fresh());
        $this->assertDatabaseHas('support_team_members',['user_id'=>$u->id,'member_role'=>'agent']);
    }
}
