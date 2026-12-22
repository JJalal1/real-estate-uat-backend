<?php
namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use LogicException;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PENDING_VERIFICATION = 'pending_verification';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_BANNED = 'banned';
    public const STATUS_DELETED = 'deleted';

    public const ACCOUNT_TYPE_REGULAR = 'regular';
    public const ACCOUNT_TYPE_BROKER = 'broker';

    public const BROKER_VERIFICATION_NOT_REQUIRED = 'not_required';
    public const BROKER_VERIFICATION_NOT_SUBMITTED = 'not_submitted';
    public const BROKER_VERIFICATION_PENDING = 'pending';
    public const BROKER_VERIFICATION_APPROVED = 'approved';
    public const BROKER_VERIFICATION_REJECTED = 'rejected';

    /** @var array<string,bool> */
    private array $roleDecisionCache = [];

    /** @var array<string,bool> */
    private array $permissionDecisionCache = [];

    protected $fillable = [
        'name','email','phone','password','account_type','identity_policy_version','account_status','phone_verified_at','profile_completed_at','last_login_at','is_platform_owner',
        'broker_verification_status','broker_verification_submitted_at','broker_verified_at','broker_verified_by_user_id','broker_verification_note',
    ];

    protected $hidden = ['password','remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'profile_completed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'broker_verification_submitted_at' => 'datetime',
            'broker_verified_at' => 'datetime',
            'broker_enrolled_at' => 'datetime',
            'is_platform_owner' => 'boolean',
            'identity_policy_version' => 'integer',
            'password' => 'hashed',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (User $user): void {
            if ($user->is_platform_owner) {
                throw new LogicException('The platform owner account cannot be deleted.');
            }
        });
    }

    public function properties(): HasMany { return $this->hasMany(Property::class); }
    public function apiTokens(): HasMany { return $this->hasMany(ApiToken::class); }
    public function verificationChallenges(): HasMany { return $this->hasMany(VerificationChallenge::class); }
    public function roles(): BelongsToMany { return $this->belongsToMany(Role::class,'user_role')->withPivot(['assigned_by_user_id','created_at']); }
    public function permissionOverrides(): HasMany { return $this->hasMany(UserPermissionOverride::class); }
    public function brokerCellAssignments(): HasMany { return $this->hasMany(BrokerCellAssignment::class, 'broker_user_id'); }
    public function brokerVerificationDocuments(): HasMany { return $this->hasMany(BrokerVerificationDocument::class, 'user_id'); }
    public function accountVerificationProfile(): HasOne { return $this->hasOne(AccountVerificationProfile::class, 'user_id'); }
    public function listingComments(): HasMany { return $this->hasMany(ListingComment::class, 'author_user_id'); }
    public function supportCases(): HasMany { return $this->hasMany(SupportCase::class, 'requester_user_id'); }
    public function messageParticipants(): HasMany { return $this->hasMany(MessageThreadParticipant::class, 'user_id'); }
    public function appNotifications(): HasMany { return $this->hasMany(UserNotification::class, 'user_id'); }

    public function moderationActions(): HasMany
    {
        return $this->hasMany(SupportModerationAction::class);
    }

    public function scopeWithoutSupportAccountRestriction(Builder $query): Builder
    {
        return $query->whereDoesntHave('moderationActions', fn (Builder $rule) => $rule->select('support_moderation_actions.id')
            ->where('scope', 'account')->effective());
    }

    public function supportAccountRestriction(): ?SupportModerationAction
    {
        $columns = config('cloud_events.worker_only')
            ? ['id', 'user_id', 'scope', 'restriction_kind', 'lifted_at', 'expires_at'] : ['*'];
        return $this->moderationActions()->where('scope', 'account')->effective()
            ->orderByRaw('CASE WHEN restriction_kind = ? THEN 1 ELSE 0 END', [SupportModerationAction::AUTOMATIC_KIND])
            ->orderByRaw('CASE WHEN expires_at IS NULL THEN 0 ELSE 1 END')->orderByDesc('expires_at')->latest('id')->first($columns);
    }

    public function automaticAccountSuspension(?SupportModerationAction $effective = null): ?SupportModerationAction
    {
        $effective ??= $this->supportAccountRestriction();
        if ($effective?->restriction_kind === SupportModerationAction::AUTOMATIC_KIND && $effective->expires_at?->isFuture()) return $effective;
        if ($effective?->restriction_kind !== 'debt_payment_only' || !$this->paymentOnlyRestriction()) return null;

        return $this->moderationActions()->where('scope', 'account')->where('restriction_kind', SupportModerationAction::AUTOMATIC_KIND)
            ->effective()->orderByDesc('expires_at')->latest('id')->first();
    }

    public function paymentOnlyRestriction(): ?SupportModerationAction
    {
        if ($this->account_status !== self::STATUS_ACTIVE || !$this->hasVerifiedContact()) return null;
        $active = $this->moderationActions()->where('scope', 'account')->effective()
            ->where(fn (Builder $query) => $query->whereNull('restriction_kind')
                ->orWhere('restriction_kind', '<>', SupportModerationAction::AUTOMATIC_KIND))->limit(2)->get();
        if ($active->count() !== 1) return null;
        $restriction = $active->first();

        return $restriction->restriction_kind === 'debt_payment_only' && $restriction->financial_receivable_id ? $restriction : null;
    }

    public function hasPublicationRestriction(): bool
    {
        return $this->moderationActions()->where('scope', 'publication')->effective()->exists();
    }

    public function hasVerifiedContact(): bool
    {
        return $this->phone_verified_at !== null || $this->email_verified_at !== null;
    }

    public function scopeWithVerifiedContact(Builder $query): Builder
    {
        return $query->where(fn (Builder $contact) => $contact
            ->whereNotNull($contact->qualifyColumn('phone_verified_at'))
            ->orWhereNotNull($contact->qualifyColumn('email_verified_at')));
    }

    public function isActive(): bool
    {
        return $this->account_status === self::STATUS_ACTIVE && $this->hasVerifiedContact()
            && $this->supportAccountRestriction() === null;
    }

    public function publicAvatarUrl(): ?string
    {
        if (!$this->public_professional_photo_path || !$this->isActive()
            || !($this->hasMarketplaceProfessionalProfile() || $this->hasApprovedVerificationProfile())) return null;
        return url('/api/advertisers/'.$this->id.'/photo').'?v='.substr(hash('sha256', $this->public_professional_photo_path), 0, 16).'&format=jpeg-v1';
    }

    public function verificationProfile(): ?AccountVerificationProfile
    {
        if ($this->relationLoaded('accountVerificationProfile')) {
            return $this->accountVerificationProfile;
        }
        return $this->accountVerificationProfile()->first();
    }

    public function verificationProfileType(): ?string
    {
        return $this->verificationProfile()?->type;
    }

    public function verificationStatus(): string
    {
        return $this->verificationProfile()?->status ?? AccountVerificationProfile::STATUS_NOT_SUBMITTED;
    }

    public function hasApprovedVerificationProfile(?string $type = null): bool
    {
        $profile = $this->verificationProfile();
        if (! $profile || ! $profile->isApproved()) return false;
        return $type === null || $profile->type === $type;
    }

    public function isBrokerAccount(): bool
    {
        if ($this->broker_enrolled_at !== null) return true;
        $profile = $this->verificationProfile();
        if ($profile) return $profile->type === AccountVerificationProfile::TYPE_BROKER;
        return $this->account_type === self::ACCOUNT_TYPE_BROKER;
    }

    public function isRegularAccount(): bool
    {
        return ! $this->isBrokerAccount();
    }

    public function isBrokerVerified(): bool
    {
        $profile = $this->verificationProfile();
        if ($profile) {
            return $profile->type === AccountVerificationProfile::TYPE_BROKER && $profile->isApproved();
        }
        return $this->account_type === self::ACCOUNT_TYPE_BROKER
            && $this->broker_verification_status === self::BROKER_VERIFICATION_APPROVED
            && $this->broker_verified_at !== null;
    }

    public function isOwnerVerified(): bool
    {
        return $this->hasApprovedVerificationProfile(AccountVerificationProfile::TYPE_OWNER);
    }

    public function isOfficeVerified(): bool
    {
        return $this->hasApprovedVerificationProfile(AccountVerificationProfile::TYPE_OFFICE);
    }

    public function hasMarketplaceProfessionalProfile(): bool
    {
        return $this->broker_enrolled_at !== null || $this->isBrokerVerified() || $this->isOfficeVerified();
    }

    public function canCreateListings(): bool
    {
        return $this->support_publication_hold_case_id === null && $this->canManageExistingListings()
            && !$this->hasPublicationRestriction();
    }

    public function canManageExistingListings(): bool
    {
        // Earlier registration stored the account name without a completion timestamp.
        return $this->isActive() && ((int) $this->identity_policy_version < 2
            || $this->profile_completed_at !== null || $this->hasApprovedVerificationProfile());
    }

    public function hasRole(string $key): bool
    {
        if (array_key_exists($key, $this->roleDecisionCache)) {
            return $this->roleDecisionCache[$key];
        }
        $allowed = $this->relationLoaded('roles')
            ? $this->roles->contains('key',$key)
            : $this->roles()->where('roles.key',$key)->exists();
        return $this->roleDecisionCache[$key] = $allowed;
    }

    public function hasPermission(string $key): bool
    {
        if (array_key_exists($key, $this->permissionDecisionCache)) {
            return $this->permissionDecisionCache[$key];
        }
        if ($this->is_platform_owner || $this->hasRole('super_admin')) {
            return $this->permissionDecisionCache[$key] = true;
        }
        $permission=Permission::query()->where('key',$key)->first();
        if (! $permission) return $this->permissionDecisionCache[$key] = false;
        $override=$this->permissionOverrides()->where('permission_id',$permission->id)->value('effect');
        if ($override === 'deny') return $this->permissionDecisionCache[$key] = false;
        if ($override === 'allow') return $this->permissionDecisionCache[$key] = true;
        $allowed = $this->roles()->whereHas('permissions',fn($q)=>$q->where('permissions.id',$permission->id))->exists();
        return $this->permissionDecisionCache[$key] = $allowed;
    }

    public function roleKeys(): array
    {
        if (! $this->relationLoaded('roles')) $this->load('roles');
        return $this->roles->pluck('key')->sort()->values()->all();
    }

    public function effectivePermissionKeys(): array
    {
        if ($this->is_platform_owner || $this->hasRole('super_admin')) {
            return Permission::query()->orderBy('key')->pluck('key')->all();
        }
        $roleIds=$this->roles()->pluck('roles.id')->all();
        $rolePermissionKeys=Permission::query()
            ->whereHas('roles',fn($q)=>$q->whereIn('roles.id',$roleIds))
            ->pluck('key')->all();
        $effective=array_fill_keys($rolePermissionKeys,true);
        foreach($this->permissionOverrides()->with('permission')->get() as $override){
            if ($override->effect === 'allow') $effective[$override->permission->key]=true;
            if ($override->effect === 'deny') unset($effective[$override->permission->key]);
        }
        $keys=array_keys($effective); sort($keys); return $keys;
    }
}
