<?php
namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserPermissionOverride;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccessControlService
{
    public const ROLE_SUPER_ADMIN='super_admin';
    public const ROLE_REGISTERED_USER='registered_user';

    public function __construct(private readonly AuditLogService $audit) {}

    public function ensureRegisteredUser(User $user, ?User $actor = null): void
    {
        $role = Role::query()->where('key', self::ROLE_REGISTERED_USER)->first();
        if (!$role) return;

        $user->roles()->newPivotStatement()->insertOrIgnore([
            'user_id' => $user->id,
            'role_id' => $role->id,
            'assigned_by_user_id' => $actor?->id,
            'created_at' => now(),
        ]);
    }

    public function bootstrapPlatformOwner(User $user): void
    {
        DB::transaction(function () use ($user): void {
            if ($user->email === 'stage5-owner@local.invalid') throw new \RuntimeException('Stage 5 placeholder cannot be platform owner.');
            User::query()->where('is_platform_owner',true)->where('id','<>',$user->id)->update(['is_platform_owner'=>false]);
            $user->forceFill(['is_platform_owner'=>true])->save();
            $role=Role::query()->where('key',self::ROLE_SUPER_ADMIN)->firstOrFail();
            $user->roles()->syncWithoutDetaching([$role->id=>['assigned_by_user_id'=>$user->id,'created_at'=>now()]]);
            $this->ensureRegisteredUser($user,$user);
            $this->audit->record($user,'access.platform_owner_bootstrapped',$user,['source'=>'stage7_installer'],null,$user->id);
        });
    }

    public function replaceRoles(User $actor, User $target, array $roleKeys, Request $request): User
    {
        $roleKeys=array_values(array_unique($roleKeys));
        if (in_array('support_manager', $roleKeys, true)) {
            throw ValidationException::withMessages(['role_keys' => ['هذا الدور ملغى من مركز الدعم.']]);
        }
        $known=Role::query()->whereIn('key',$roleKeys)->get();
        if ($known->count() !== count($roleKeys)) throw ValidationException::withMessages(['role_keys'=>['One or more roles are unknown.']]);
        $targetHasSuperAdmin=$target->hasRole(self::ROLE_SUPER_ADMIN);
        $requestsSuperAdmin=in_array(self::ROLE_SUPER_ADMIN,$roleKeys,true);
        if (($requestsSuperAdmin !== $targetHasSuperAdmin) && ! $actor->is_platform_owner) {
            throw ValidationException::withMessages(['role_keys'=>['Only the platform owner may grant or remove Super Admin.']]);
        }
        if ($target->is_platform_owner && ! $requestsSuperAdmin) {
            throw ValidationException::withMessages(['role_keys'=>['The platform owner cannot lose Super Admin.']]);
        }
        if ($target->is_platform_owner && $actor->id !== $target->id && ! $actor->is_platform_owner) {
            throw ValidationException::withMessages(['role_keys'=>['Only the platform owner may change the platform owner roles.']]);
        }
        if (! in_array(self::ROLE_REGISTERED_USER,$roleKeys,true)) $roleKeys[]=self::ROLE_REGISTERED_USER;

        return DB::transaction(function () use ($actor,$target,$roleKeys,$request): User {
            $target = $this->lockExistingAccount($target);
            $roles=Role::query()->whereIn('key',$roleKeys)->get();
            $sync=[];
            foreach($roles as $role) $sync[$role->id]=['assigned_by_user_id'=>$actor->id,'created_at'=>now()];
            $before=$target->roles()->pluck('key')->sort()->values()->all();
            $target->roles()->sync($sync);
            if (in_array('support_agent', $roleKeys, true)) {
                app(SupportTeamRoutingService::class)->ensureSupportAgent($target->fresh());
            }

            // Administrative roles/permissions are intentionally independent from
            // the public account verification type (owner/broker/office). Assigning
            // a role must never silently change a user's verified public identity.
            $after=$target->roles()->pluck('key')->sort()->values()->all();
            $this->audit->record($actor,'access.roles_changed',$target,[
                'before'=>$before,
                'after'=>$after,
            ],$request,$target->id);
            return $target->fresh(['roles','permissionOverrides.permission']);
        });
    }

    public function replaceOverrides(User $actor, User $target, array $overrides, Request $request): User
    {
        if ($target->is_platform_owner && $actor->id !== $target->id && ! $actor->is_platform_owner) {
            throw ValidationException::withMessages(['overrides'=>['Only the platform owner may change owner permission overrides.']]);
        }

        return DB::transaction(function () use ($actor,$target,$overrides,$request): User {
            $target = $this->lockExistingAccount($target);
            $before=$target->permissionOverrides()->with('permission')->get()->map(fn($o)=>['key'=>$o->permission->key,'effect'=>$o->effect])->values()->all();
            $target->permissionOverrides()->delete();
            foreach($overrides as $item){
                $permission=Permission::query()->where('key',$item['permission_key'])->firstOrFail();
                UserPermissionOverride::query()->create([
                    'user_id'=>$target->id,'permission_id'=>$permission->id,'effect'=>$item['effect'],
                    'assigned_by_user_id'=>$actor->id,'reason'=>$item['reason'] ?? null,
                ]);
            }
            $fresh=$target->fresh(['roles','permissionOverrides.permission']);
            $after=$fresh->permissionOverrides->map(fn($o)=>['key'=>$o->permission->key,'effect'=>$o->effect])->values()->all();
            $this->audit->record($actor,'access.permission_overrides_changed',$target,['before'=>$before,'after'=>$after],$request,$target->id);
            return $fresh;
        });
    }

    public function changeStatus(User $actor, User $target, string $status, Request $request, ApiTokenService $tokens): User
    {
        if ($target->is_platform_owner && $status !== User::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['account_status'=>['The platform owner cannot be suspended, banned, or demoted to pending verification.']]);
        }
        return DB::transaction(function () use ($actor,$target,$status,$request,$tokens): User {
            $target = $this->lockExistingAccount($target);
            if ($status === User::STATUS_ACTIVE && !$target->hasVerifiedContact()) {
                throw ValidationException::withMessages(['account_status'=>['A verified email or phone is required before activating the account.']]);
            }
            $before=$target->account_status;
            $target->forceFill(['account_status'=>$status])->save();
            if (in_array($status,[User::STATUS_SUSPENDED,User::STATUS_BANNED,User::STATUS_PENDING_VERIFICATION],true)) $tokens->revokeAll($target);
            $this->audit->record($actor,'account.status_changed',$target,['before'=>$before,'after'=>$status],$request,$target->id);
            return $target->fresh(['roles','permissionOverrides.permission']);
        });
    }

    private function lockExistingAccount(User $target): User
    {
        return User::query()->where('account_status', '<>', User::STATUS_DELETED)->lockForUpdate()->findOrFail($target->id);
    }
}
