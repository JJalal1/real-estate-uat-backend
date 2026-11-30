<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\AccessControlService;
use App\Services\ApiTokenService;
use App\Services\AuditLogService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AccessControlController extends Controller
{
    private const STAFF_ROLES = [
        'super_admin', 'platform_admin', 'permissions_manager', 'support_manager',
        'support_agent', 'regions_manager', 'content_moderator',
    ];

    public function __construct(
        private readonly AccessControlService $access,
        private readonly AuditLogService $audit,
        private readonly ApiTokenService $tokens,
    ) {}

    public function catalog(Request $request): JsonResponse
    {
        $roles=Role::query()->where('key', '<>', 'support_manager')->orderBy('id')->get(['key','name_ar','name_en']);
        $permissions=Permission::query()->orderBy('scope')->orderBy('key')->get(['key','name_ar','name_en','scope']);
        return response()->json(['data'=>['roles'=>$roles,'permissions'=>$permissions]]);
    }

    public function users(Request $request): JsonResponse
    {
        $v = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', Rule::in(['user', 'broker', 'office', 'owner', 'staff'])],
            'status' => ['nullable', Rule::in([User::STATUS_ACTIVE, User::STATUS_PENDING_VERIFICATION, User::STATUS_SUSPENDED, User::STATUS_BANNED])],
        ]);
        $query=User::query()
            ->with(['roles.permissions:id,key','permissionOverrides.permission:id,key','accountVerificationProfile'])
            ->withExists($this->accountRestrictionFlags())
            ->where('account_status', '<>', User::STATUS_DELETED)
            ->where('email','<>','stage5-owner@local.invalid')
            ->when(isset($v['user_id']), fn (Builder $query) => $query->whereKey($v['user_id']));
        if (isset($v['status'])) {
            $this->filterUserStatus($query, $v['status']);
        }
        if (isset($v['type'])) {
            $this->filterUserType($query, $v['type']);
        }
        $search=trim((string)($v['search'] ?? ''));
        if ($search !== '') $query->where(fn($q)=>$q->where('name','like','%'.$search.'%')->orWhere('email','like','%'.$search.'%')->orWhere('phone','like','%'.$search.'%'));
        $page=$query->orderByDesc('is_platform_owner')->orderBy('id')->paginate((int)($v['per_page'] ?? 25));
        $allPermissionKeys=Permission::query()->orderBy('key')->pluck('key')->all();
        return response()->json([
            'data'=>collect($page->items())->map(fn(User $u)=>$this->userData($u,$allPermissionKeys))->values(),
            'meta'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()],
        ]);
    }

    private function accountRestrictionFlags(): array
    {
        return [
            'moderationActions as has_account_restriction' => fn (Builder $action) => $this->accountRestrictions($action),
            'moderationActions as has_permanent_account_restriction' => fn (Builder $action) => $this->accountRestrictions($action, permanent: true),
        ];
    }

    private function accountRestrictions(Builder $action, bool $permanent = false): Builder
    {
        return $action->where('scope', 'account')->effective()
            ->when($permanent, fn (Builder $query) => $query->where(fn (Builder $kind) => $kind
                ->where('restriction_kind', 'permanent')
                ->orWhere(fn (Builder $legacy) => $legacy->whereNull('restriction_kind')->whereNull('expires_at'))));
    }

    private function filterUserStatus(Builder $query, string $status): void
    {
        $activeRestriction = fn (Builder $action) => $this->accountRestrictions($action);
        $permanentRestriction = fn (Builder $action) => $this->accountRestrictions($action, permanent: true);

        match ($status) {
            User::STATUS_BANNED => $query->where(fn (Builder $account) => $account->where('account_status', User::STATUS_BANNED)
                ->orWhereHas('moderationActions', $permanentRestriction)),
            User::STATUS_SUSPENDED => $query->where('account_status', '<>', User::STATUS_BANNED)
                ->whereDoesntHave('moderationActions', $permanentRestriction)
                ->where(fn (Builder $account) => $account->where('account_status', User::STATUS_SUSPENDED)
                    ->orWhereHas('moderationActions', $activeRestriction)),
            default => $query->where('account_status', $status)->whereDoesntHave('moderationActions', $activeRestriction),
        };
    }

    private function filterUserType(Builder $query, string $type): void
    {
        $staff = fn (Builder $roles) => $roles->whereIn('roles.key', self::STAFF_ROLES);
        if ($type === 'staff') {
            $query->where(fn (Builder $account) => $account->where('is_platform_owner', true)->orWhereHas('roles', $staff));

            return;
        }
        $query->where('is_platform_owner', false)->whereDoesntHave('roles', $staff);
        $profile = fn (Builder $profile, string $kind) => $profile->where('type', $kind);
        $office = fn (Builder $account) => $account->where(fn (Builder $enrolled) => $enrolled
            ->whereNotNull('marketplace_is_office')->where('marketplace_is_office', true))
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('marketplace_is_office')
                ->whereHas('accountVerificationProfile', fn (Builder $q) => $profile($q, 'office')));
        $broker = fn (Builder $account) => $account->whereNotNull('broker_enrolled_at')
            ->orWhere('account_type', User::ACCOUNT_TYPE_BROKER)
            ->orWhereHas('accountVerificationProfile', fn (Builder $q) => $q->whereIn('type', ['broker', 'office']));

        match ($type) {
            'office' => $query->where($office),
            'broker' => $query->whereNot($office)->where($broker),
            'owner' => $query->whereNot($office)->whereNot($broker)
                ->whereHas('accountVerificationProfile', fn (Builder $q) => $profile($q, 'owner')),
            'user' => $query->whereNot($office)->whereNot($broker)
                ->whereDoesntHave('accountVerificationProfile', fn (Builder $q) => $profile($q, 'owner')),
        };
    }

    public function updateStatus(Request $request, User $user): JsonResponse
    {
        abort_if($user->account_status === User::STATUS_DELETED, 404);
        $v=$request->validate(['account_status'=>['required',Rule::in([User::STATUS_ACTIVE,User::STATUS_PENDING_VERIFICATION,User::STATUS_SUSPENDED,User::STATUS_BANNED])]]);
        $updated=$this->access->changeStatus($request->user(),$user,(string)$v['account_status'],$request,$this->tokens);
        return response()->json(['message'=>'Account status updated.','data'=>['user'=>$this->userData($updated)]]);
    }

    public function updateRoles(Request $request, User $user): JsonResponse
    {
        abort_if($user->account_status === User::STATUS_DELETED, 404);
        $v=$request->validate(['role_keys'=>['present','array','max:8'],'role_keys.*'=>['string','max:80','distinct']]);
        $updated=$this->access->replaceRoles($request->user(),$user,$v['role_keys'],$request);
        return response()->json(['message'=>'Roles updated.','data'=>['user'=>$this->userData($updated)]]);
    }

    public function updatePermissionOverrides(Request $request, User $user): JsonResponse
    {
        abort_if($user->account_status === User::STATUS_DELETED, 404);
        $v=$request->validate([
            'overrides'=>['present','array','max:50'],
            'overrides.*.permission_key'=>['required','string','max:120','distinct'],
            'overrides.*.effect'=>['required',Rule::in(['allow','deny'])],
            'overrides.*.reason'=>['nullable','string','max:500'],
        ]);
        foreach($v['overrides'] as $item){
            if (! Permission::query()->where('key',$item['permission_key'])->exists()) {
                return response()->json(['message'=>'Unknown permission key: '.$item['permission_key'],'code'=>'VALIDATION_ERROR'],422);
            }
        }
        $updated=$this->access->replaceOverrides($request->user(),$user,$v['overrides'],$request);
        return response()->json(['message'=>'Permission overrides updated.','data'=>['user'=>$this->userData($updated)]]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $v=$request->validate([
            'action'=>['nullable','string','max:120'],'action_prefix'=>['nullable','string','max:120'],
            'actor_user_id'=>['nullable','integer','exists:users,id'],'target_user_id'=>['nullable','integer','exists:users,id'],
            'per_page'=>['nullable','integer','min:1','max:100'],
        ]);
        $query=AuditLog::query()->withoutErasedStaff()->latest('id');
        if (! empty($v['action'])) $query->where('action',(string)$v['action']);
        if (! empty($v['action_prefix'])) $query->where('action','like',(string)$v['action_prefix'].'%');
        if (! empty($v['actor_user_id'])) $query->where('actor_user_id',(int)$v['actor_user_id']);
        if (! empty($v['target_user_id'])) $query->where('target_user_id',(int)$v['target_user_id']);
        $page=$query->paginate((int)($v['per_page'] ?? 50));
        return response()->json(['data'=>collect($page->items())->map(fn(AuditLog $log)=>[
            'id'=>$log->id,'actor_user_id'=>$log->actor_user_id,'actor_name'=>$log->actor_name_snapshot,
            'target_user_id'=>$log->target_user_id,'action'=>$log->action,'subject_type'=>$log->subject_type,
            'subject_id'=>$log->subject_id,'metadata'=>$log->metadata,'created_at'=>$log->created_at?->toIso8601String(),
        ])->values(),'meta'=>['current_page'=>$page->currentPage(),'last_page'=>$page->lastPage(),'total'=>$page->total()]]);
    }

    private function userData(User $user, ?array $allPermissionKeys=null): array
    {
        $user->loadMissing(['roles.permissions:id,key','permissionOverrides.permission:id,key','accountVerificationProfile']);
        if ($user->has_account_restriction === null) {
            $user->loadExists($this->accountRestrictionFlags());
        }
        $effectiveStatus = match (true) {
            $user->account_status === User::STATUS_BANNED || $user->has_permanent_account_restriction => User::STATUS_BANNED,
            $user->has_account_restriction => User::STATUS_SUSPENDED,
            default => $user->account_status,
        };
        $verificationType = $user->accountVerificationProfile?->type;
        $category = match (true) {
            $user->is_platform_owner || $user->roles->whereIn('key', self::STAFF_ROLES)->isNotEmpty() => 'staff',
            $user->marketplace_is_office === null ? $verificationType === 'office' : (bool) $user->marketplace_is_office => 'office',
            $user->broker_enrolled_at !== null || $user->account_type === User::ACCOUNT_TYPE_BROKER
                || in_array($verificationType, ['broker', 'office'], true) => 'broker',
            $verificationType === 'owner' => 'owner',
            default => 'user',
        };
        return [
            'id'=>(int)$user->id,'name'=>$user->name,'email'=>$user->email,'phone'=>$user->phone,
            'account_status'=>$user->account_status,'effective_account_status'=>$effectiveStatus,
            'phone_verified_at'=>$user->phone_verified_at?->toIso8601String(),
            'account_type'=>$user->account_type,'broker_verification_status'=>$user->broker_verification_status,
            'account_category'=>$category,
            'verification_type'=>$verificationType,
            'verification_status'=>$user->accountVerificationProfile?->status ?? 'not_submitted',
            'created_at'=>$user->created_at?->toIso8601String(),
            'is_platform_owner'=>(bool)$user->is_platform_owner,'roles'=>$user->roles->pluck('key')->sort()->values()->all(),
            'permissions'=>$this->effectivePermissionsFromLoaded($user,$allPermissionKeys),
            'permission_overrides'=>$user->permissionOverrides->map(fn($o)=>[
                'permission_key'=>$o->permission->key,'effect'=>$o->effect,'reason'=>$o->reason,
            ])->values()->all(),
        ];
    }

    private function effectivePermissionsFromLoaded(User $user, ?array $allPermissionKeys=null): array
    {
        if ($user->is_platform_owner || $user->roles->contains('key','super_admin')) {
            return $allPermissionKeys ?? Permission::query()->orderBy('key')->pluck('key')->all();
        }
        $effective=[];
        foreach($user->roles as $role){
            foreach($role->permissions as $permission) $effective[$permission->key]=true;
        }
        foreach($user->permissionOverrides as $override){
            if(!$override->permission) continue;
            if($override->effect==='allow') $effective[$override->permission->key]=true;
            if($override->effect==='deny') unset($effective[$override->permission->key]);
        }
        $keys=array_keys($effective);sort($keys);return $keys;
    }
}
