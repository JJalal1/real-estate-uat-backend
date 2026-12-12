<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;

final class AndroidRestoreEligibility
{
    public const TOKEN_NAME = 'android-restore';

    public static function fingerprint(User $user): ?string
    {
        // Preserve OTP/ordinary sign-in for staff, elevated grants and professional identities.
        if ($user->is_platform_owner || !$user->isActive()
            || array_diff($user->roleKeys(), ['registered_user']) !== []
            || $user->permissionOverrides()->where('effect', 'allow')->exists()
            || $user->hasMarketplaceProfessionalProfile()) {
            return null;
        }

        $lastAccessChange = AuditLog::query()->where('target_user_id', $user->id)->whereIn('action', [
            'access.roles_changed', 'access.permission_overrides_changed', 'account.status_changed',
        ])->max('id');
        $lastAccountRestriction = $user->moderationActions()->where('scope', 'account')->max('id');

        return hash_hmac('sha256', json_encode([
            $user->id, $user->phone, $user->email, $user->getAuthPassword(),
            $user->phone_verified_at?->toIso8601String(), $user->email_verified_at?->toIso8601String(),
            $user->roleKeys(), $user->effectivePermissionKeys(), $lastAccessChange, $lastAccountRestriction,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
