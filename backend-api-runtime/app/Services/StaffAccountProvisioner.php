<?php
namespace App\Services;

use App\Models\Role;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StaffAccountProvisioner
{
    public function __construct(private readonly AuditLogService $audit) {}

    public function prepare(array $accounts, bool $apply=false): array
    {
        validator(['accounts'=>$accounts],['accounts'=>['required','array','min:1','max:5'],'accounts.*.name'=>['required','string','max:120'],
            'accounts.*.phone'=>['required','string','regex:/^(?:\+967|00967|967)?7[0-9]{8}$/D'],
            'accounts.*.role'=>['required','in:owner,support_agent']])->validate();
        return DB::transaction(function () use ($accounts,$apply): array {
            if (DB::getDriverName()==='pgsql') DB::select("SELECT pg_advisory_xact_lock(hashtextextended('aqari-staff-provisioning-v1',0))");
            $roles=Role::whereIn('key',['registered_user','support_agent'])->get()->keyBy('key');
            if ($roles->count()!==2) throw new \RuntimeException('Required existing roles are missing.');
            $result=[]; $seen=[];
            $owner=User::where('is_platform_owner',true)->lockForUpdate()->first();
            foreach ($accounts as $account) {
                $local=preg_replace('/^(?:\+967|00967|967)/','',$account['phone']);
                $last4=substr($local,-4);
                if (isset($seen[$local])) { $result[]=['last4'=>$last4,'id'=>null,'role'=>$account['role'],'status'=>'conflict_duplicate_input']; continue; }
                $seen[$local]=true;
                $aliases=[$local,'+967'.$local,'967'.$local,'00967'.$local,'0'.$local];
                $query=User::query();
                if (DB::getDriverName()==='pgsql') {
                    $digits=[$local,'967'.$local,'00967'.$local,'0'.$local];
                    $query->whereRaw("regexp_replace(COALESCE(phone,''),'[^0-9]','','g') IN (?,?,?,?)",$digits);
                } else $query->whereIn('phone',$aliases);
                $candidates=$query->lockForUpdate()->get();
                if ($candidates->count()>1) { $result[]=['last4'=>$last4,'id'=>null,'role'=>$account['role'],'status'=>'conflict_equivalent_numbers']; continue; }
                $user=$candidates->first();
                $previouslyPrepared=$user && AuditLog::where('action','infrastructure.staff_prepared')->where('target_user_id',$user->id)->exists();
                if ($user && (trim($user->name)!==trim($account['name']) ||
                    ($user->phone_verified_at===null && (!$previouslyPrepared ||
                        (!str_ends_with($user->email,'@phone.local.invalid') && $user->email_verified_at===null))))) {
                    $result[]=['last4'=>$last4,'id'=>$user->id,'role'=>$account['role'],'status'=>'conflict_identity_unproved']; continue;
                }
                if ($account['role']==='owner' && $owner && (!$user || $owner->id!==$user->id)) {
                    $result[]=['last4'=>$last4,'id'=>$user?->id,'role'=>'owner','status'=>'conflict_existing_owner']; continue;
                }
                if (!$apply) {
                    $result[]=['last4'=>$last4,'id'=>$user?->id,'role'=>$account['role'],'status'=>$user?'dry_run_reuse':'dry_run_create_unverified']; continue;
                }
                if (!$user) {
                    // Same internal-address pattern as the approved phone-only
                    // login path. This is not a verified or deliverable email.
                    $user=User::create(['name'=>trim($account['name']),'phone'=>'+967'.$local,
                        'email'=>'wa_'.substr(hash('sha256',$local.'|'.Str::uuid()),0,32).'@phone.local.invalid',
                        'password'=>Str::random(80),'account_type'=>User::ACCOUNT_TYPE_REGULAR,
                        'identity_policy_version'=>2,'account_status'=>User::STATUS_PENDING_VERIFICATION]);
                    $this->audit->record(null,'infrastructure.staff_prepared',$user,['operator'=>'authorized_console','last4'=>$last4,'requested_role'=>$account['role']],null,$user->id);
                }
                app(AccessControlService::class)->ensureRegisteredUser($user);
                if ($account['role']==='support_agent' && !$user->roles()->where('key','support_agent')->exists()) {
                    $user->roles()->attach($roles['support_agent']->id,['assigned_by_user_id'=>$owner?->id,'created_at'=>now()]);
                    $this->audit->record($owner,'access.roles_changed',$user,['operator'=>'authorized_console','added'=>['support_agent']],null,$user->id);
                }
                $fresh=$user->fresh();
                if ($account['role']==='support_agent') app(SupportTeamRoutingService::class)->ensureSupportAgent($fresh);
                $result[]=['last4'=>$last4,'id'=>$fresh->id,'role'=>$account['role']==='owner' && !$fresh->is_platform_owner?'owner_pending_identity':$account['role'],
                    'status'=>$fresh->isActive()?'activation_verified':'prepared_waiting_verification',
                    'phone_verified'=>$fresh->phone_verified_at!==null,'email_verified'=>$fresh->email_verified_at!==null];
            }
            return $result;
        },3);
    }
}
