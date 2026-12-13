<?php

namespace App\Services;

use App\Models\PropertyPayment;
use App\Models\PropertyPlatformReceivable;
use App\Models\User;
use Illuminate\Http\Request;

final class PaymentOnlyAccountAccess
{
    public function allows(Request $request, User $user): bool
    {
        $restriction = $user->paymentOnlyRestriction();
        if (!$restriction) return false;

        // issue() already allows a fresh login for this restriction so the user
        // can settle the permitted debt. The explicit-bearer web bridge changes
        // only its credential transport; all financial resource gates stay below.
        if ($request->routeIs('auth.me', 'auth.logout', 'auth.web-session', 'finance.account',
            'account.erasure.overview', 'account.erasure.perform')) return true;

        $due = PropertyPlatformReceivable::query()->whereKey($restriction->financial_receivable_id)
            ->owedBy($user->id)->first();
        if (!$due) return false;

        if ($request->routeIs('finance.receivable.show', 'finance.receivable.pay')) {
            $parameter = $request->route('receivable');
            return (int) ($parameter instanceof PropertyPlatformReceivable ? $parameter->id : $parameter) === (int) $due->id;
        }
        if ($request->routeIs('finance.payment.proof.show', 'finance.payment.proof.submit')) {
            $parameter = $request->route('payment');
            return PropertyPayment::query()->whereKey($parameter instanceof PropertyPayment ? $parameter->id : $parameter)
                ->where('payer_user_id', $user->id)->where('deal_financial_term_id', $due->deal_financial_term_id)
                ->where('mode', 'platform_receivable')->exists();
        }

        return false;
    }
}
