<?php

namespace App\Services\ContentModeration;

use App\Models\SupportModerationAction;
use App\Models\User;
use App\Services\ApiTokenService;
use Illuminate\Http\Exceptions\HttpResponseException;

final class CapabilityRestriction
{
    public function lockAndAssert(User $user, string $scope): void
    {
        $locked = User::query()->lockForUpdate()->findOrFail($user->id);
        abort_unless($locked->account_status === User::STATUS_ACTIVE, 403);
        app(ApiTokenService::class)->requireUnrestrictedAccount($locked);
        $this->assertAllowed($locked, $scope);
    }

    public function assertAllowed(User $user, string $scope): void
    {
        $decision = $user->moderationActions()->where('scope', $scope)
            ->where('restriction_kind', SupportModerationAction::AUTOMATIC_KIND)->effective()
            ->orderByDesc('expires_at')->latest('id')->first();
        if (!$decision) return;

        throw new HttpResponseException(response()->json([
            'code' => 'ACCOUNT_MODERATED', 'scope' => $scope, 'notice_id' => $decision->id,
            'message' => $decision->reason, 'reason' => $decision->reason,
            'expires_at' => $decision->expires_at?->toIso8601String(),
        ], 403)->header('Cache-Control', 'private, no-store'));
    }
}
