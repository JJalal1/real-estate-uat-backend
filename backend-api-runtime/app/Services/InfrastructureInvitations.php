<?php
namespace App\Services;

use App\Models\ApiToken;
use App\Models\InfrastructureInvitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class InfrastructureInvitations
{
    public function __construct(private readonly AuditLogService $audit) {}

    public function issue(User $user, string $subject, bool $claimOwner=false): array
    {
        abort_unless(config('infrastructure.enabled') && preg_match('/^accounts\.google\.com:[0-9]{5,64}$/D',$subject),422);
        abort_if(in_array($user->account_status,[User::STATUS_SUSPENDED,User::STATUS_BANNED,User::STATUS_DELETED],true),403);
        $secret=bin2hex(random_bytes(32));
        $invitation=InfrastructureInvitation::create(['id'=>(string)Str::uuid(),'user_id'=>$user->id,
            'token_hash'=>hash('sha256',$secret),'iap_subject'=>$subject,'expires_at'=>now()->addMinutes(min(30,(int)config('infrastructure.invitation_minutes'))),'claim_owner'=>$claimOwner]);
        $this->audit->record(null,'infrastructure.invitation_issued',$user,['operator'=>'authorized_console','invitation_id'=>$invitation->id,'subject_sha256'=>hash('sha256',$subject)],null,$user->id);
        return ['id'=>$invitation->id,'secret'=>$secret,'expires_at'=>$invitation->expires_at->toIso8601String()];
    }

    public function consume(string $id, string $secret, string $subject, Request $request): array
    {
        return DB::transaction(function () use ($id,$secret,$subject,$request): array {
            if (DB::getDriverName()==='pgsql') DB::select("SELECT pg_advisory_xact_lock(hashtextextended('aqari-staff-provisioning-v1',0))");
            $invitation=InfrastructureInvitation::whereKey($id)->lockForUpdate()->first();
            if (!$invitation) return ['error'=>404,'code'=>'INVITATION_UNAVAILABLE'];
            if ($invitation->consumed_at) return ['error'=>409,'code'=>'INVITATION_CONSUMED'];
            if ($invitation->revoked_at) return ['error'=>403,'code'=>'INVITATION_REVOKED'];
            if ($invitation->expires_at->isPast()) return ['error'=>410,'code'=>'INVITATION_EXPIRED'];
            if ($invitation->attempts>=5) return ['error'=>429,'code'=>'INVITATION_LOCKED'];
            $invitation->increment('attempts');
            if (!hash_equals($invitation->token_hash,hash('sha256',$secret)) || !hash_equals($invitation->iap_subject,$subject)) {
                $this->audit->record(null,'infrastructure.invitation_rejected',null,['invitation_id'=>$invitation->id,'attempt'=>$invitation->attempts],$request,$invitation->user_id);
                return ['error'=>403,'code'=>'INVITATION_IDENTITY_REJECTED'];
            }
            $user=User::whereKey($invitation->user_id)->lockForUpdate()->firstOrFail();
            if (in_array($user->account_status,[User::STATUS_SUSPENDED,User::STATUS_BANNED,User::STATUS_DELETED],true) || $user->supportAccountRestriction()) return ['error'=>403,'code'=>'ACCOUNT_UNAVAILABLE'];
            if ($invitation->claim_owner) {
                $owner=User::where('is_platform_owner',true)->lockForUpdate()->first();
                if ($owner && $owner->id!==$user->id) return ['error'=>409,'code'=>'PLATFORM_OWNER_CONFLICT'];
                // Never call the legacy bootstrap that demotes another owner.
                $user->forceFill(['is_platform_owner'=>true])->save();
                $role=Role::where('key','super_admin')->firstOrFail();
                if (!$user->roles()->where('roles.id',$role->id)->exists()) $user->roles()->attach($role->id,['assigned_by_user_id'=>$user->id,'created_at'=>now()]);
                app(AccessControlService::class)->ensureRegisteredUser($user);
            }
            $user=$user->fresh();
            if (!$user->hasPermission('infrastructure.billing.read')) return ['error'=>403,'code'=>'INFRASTRUCTURE_PERMISSION_REQUIRED'];
            $issued=app(ApiTokenService::class)->issue($user,$request,InfrastructureReadScope::TOKEN_NAME);
            $token=ApiToken::where('token_hash',hash('sha256',$issued['plain_text_token']))->firstOrFail();
            $token->forceFill(['expires_at'=>now()->addMinutes(min(60,(int)config('infrastructure.session_minutes')))])->save();
            DB::table('infrastructure_read_sessions')->insert(['api_token_id'=>$token->id,'invitation_id'=>$invitation->id,'expires_at'=>$token->expires_at,'created_at'=>now(),'updated_at'=>now()]);
            $invitation->update(['consumed_at'=>now()]);
            $this->audit->record($user,'infrastructure.invitation_accepted',$user,['invitation_id'=>$invitation->id,'scope'=>'infrastructure.read'],$request,$user->id);
            return ['user'=>$user,'token'=>$token,'plain'=>$issued['plain_text_token']];
        },3);
    }
    public function revoke(InfrastructureInvitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $locked=InfrastructureInvitation::whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            $locked->update(['revoked_at'=>now()]);
            $ids=DB::table('infrastructure_read_sessions')->where('invitation_id',$locked->id)->pluck('api_token_id');
            ApiToken::whereIn('id',$ids)->delete();
            $this->audit->record(null,'infrastructure.invitation_revoked',null,['invitation_id'=>$locked->id,'operator'=>'authorized_console'],null,$locked->user_id);
        });
    }
}
