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
        if (!self::appliesTo($user, $action)) return false;

        $allowed = $request->routeIs('auth.me', 'auth.logout', 'support.moderation.notice', 'support.moderation.appeal', 'notifications.index',
            'account.erasure.overview', 'account.erasure.perform',
            'notifications.unread-count', 'notifications.read', 'notifications.read-all', 'notifications.history.read-all');
        if ($action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND) {
            $allowed = $allowed || $request->routeIs('auth.web-session', 'support.user.help', 'support.user.interactions',
                'support.user.handoff', 'support.user.mine', 'support.user.case', 'support.user.reply', 'support.user.file',
                'reports.user.status', 'reports.user.submit', 'notifications.open');
            if ($request->routeIs('finance.account', 'finance.receivable.show', 'finance.receivable.pay',
                'finance.payments.mine', 'finance.payment.proof.show', 'finance.payment.proof.submit')) {
                $allowed = !$user->paymentOnlyRestriction() || app(PaymentOnlyAccountAccess::class)->allows($request, $user);
            }
        }
        if (!$allowed) return false;

        $request->attributes->set(self::ATTRIBUTE, $action);
        return true;
    }

    public static function forRequest(Request $request): ?SupportModerationAction
    {
        return $request->attributes->get(self::ATTRIBUTE);
    }

    public static function onlyNotice(Builder $query, SupportModerationAction $action): Builder
    {
        if ($action->restriction_kind === SupportModerationAction::AUTOMATIC_KIND) {
            return $query->where('user_id', $action->user_id)->where('type', 'support_moderation')
                ->where('entity_type', 'support_moderation');
        }

        $noticeId = UserNotification::query()->where('user_id', $action->user_id)
            ->where('type', 'support_moderation')->where('entity_type', 'support_moderation')->where('entity_id', $action->id)
            ->where('title', '<>', SupportModerationAction::LIFT_NOTICE_TITLE)
            ->latest('id')->select('id')->limit(1);

        return $query->where('id', '=', $noticeId);
    }
}
