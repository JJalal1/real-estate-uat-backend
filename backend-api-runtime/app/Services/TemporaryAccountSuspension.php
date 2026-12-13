<?php

namespace App\Services;

use App\Models\SupportModerationAction;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class TemporaryAccountSuspension
{
    private const ATTRIBUTE = 'temporary_account_suspension';

    public static function appliesTo(User $user, SupportModerationAction $action): bool
    {
        return $user->account_status === User::STATUS_ACTIVE && $user->phone_verified_at !== null
            && $action->scope === 'account' && $action->restriction_kind !== 'debt_payment_only'
            && $action->lifted_at === null && $action->expires_at?->isFuture() === true;
    }

    public static function allow(Request $request, User $user, SupportModerationAction $action): bool
    {
        if (!$request->routeIs('auth.me', 'auth.logout', 'support.moderation.notice', 'support.moderation.appeal', 'notifications.index',
            'account.erasure.overview', 'account.erasure.perform',
            'notifications.unread-count', 'notifications.read', 'notifications.read-all', 'notifications.history.read-all')
            || !self::appliesTo($user, $action)) {
            return false;
        }

        $request->attributes->set(self::ATTRIBUTE, $action);
        return true;
    }

    public static function forRequest(Request $request): ?SupportModerationAction
    {
        return $request->attributes->get(self::ATTRIBUTE);
    }

    public static function onlyNotice(Builder $query, SupportModerationAction $action): Builder
    {
        $noticeId = UserNotification::query()->where('user_id', $action->user_id)
            ->where('type', 'support_moderation')->where('entity_type', 'support_moderation')->where('entity_id', $action->id)
            ->where('title', '<>', SupportModerationAction::LIFT_NOTICE_TITLE)
            ->latest('id')->select('id')->limit(1);

        return $query->where('id', '=', $noticeId);
    }
}
