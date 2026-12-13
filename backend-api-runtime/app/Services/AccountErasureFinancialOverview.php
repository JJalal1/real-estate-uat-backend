<?php

namespace App\Services;

use App\Models\PropertyPlatformReceivable;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AccountErasureFinancialOverview
{
    public function forOwner(User $user, int $page = 1): array
    {
        $open = PropertyPlatformReceivable::query()->owedBy($user->id)->outstanding();
        $dues = (clone $open)->orderBy('id')->simplePaginate(20, [
            'id', 'reference', 'deal_financial_term_id', 'amount_total', 'amount_paid', 'currency', 'status', 'due_at',
        ], 'page', $page);
        $proofsInReview = DB::table('property_payments')->where('payer_user_id', $user->id)
            ->where('mode', 'platform_receivable')->whereIn('status', ['proof_submitted', 'under_review'])
            ->whereIn('deal_financial_term_id', $dues->getCollection()->pluck('deal_financial_term_id'))
            ->pluck('deal_financial_term_id')->flip();
        $payouts = DB::table('property_payouts')->where('advertiser_user_id', $user->id)->where('status', 'pending');

        return [
            'outstanding_by_currency' => (object) CurrencyTotals::sum($open->toBase(), 'amount_total - amount_paid'),
            'pending_payouts_by_currency' => (object) CurrencyTotals::sum($payouts, 'amount'),
            'receivables' => $dues->getCollection()->map(fn (PropertyPlatformReceivable $due) => [
                'id' => $due->id,
                'reference' => $due->reference,
                'reason' => 'حصة المنصة من صفقة عقارية',
                'remaining_amount' => round(max(0, $due->amount_total - $due->amount_paid), 2),
                'currency' => $due->currency,
                'due_at' => $due->due_at?->toIso8601String(),
                'status' => $due->status,
                'proof_under_review' => $proofsInReview->has($due->deal_financial_term_id),
            ])->all(),
            'page' => $dues->currentPage(),
            'has_more' => $dues->hasMorePages(),
        ];
    }
}
