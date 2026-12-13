<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyPlatformReceivable extends Model
{
    public const SUPPORT_RESTORE_REASON = 'support_restored_platform_receivable';

    protected $fillable = [
        'reference','deal_financial_term_id','property_id','advertiser_user_id','amount_total','amount_paid',
        'currency','status','confirmed_direct_at','due_at','paid_at','debtor_user_id','debtor_role',
    ];

    protected function casts(): array
    {
        return [
            'amount_total'=>'float','amount_paid'=>'float','confirmed_direct_at'=>'datetime','due_at'=>'datetime','paid_at'=>'datetime',
        ];
    }

    public function advertiser(): BelongsTo { return $this->belongsTo(User::class, 'advertiser_user_id'); }
    public function debtor(): BelongsTo { return $this->belongsTo(User::class, 'debtor_user_id'); }
    public function financialTerm(): BelongsTo { return $this->belongsTo(PropertyDealFinancialTerm::class, 'deal_financial_term_id'); }

    public function debtorId(): int
    {
        return (int) ($this->debtor_user_id ?? $this->advertiser_user_id);
    }

    public function debtorRole(): string
    {
        return $this->debtor_role ?? 'broker';
    }

    public function ledgerAccount(): string
    {
        return $this->debtorRole() === 'broker' ? 'advertiser_receivable' : 'customer_receivable';
    }

    public function scopeOwedBy(Builder $query, int $userId): Builder
    {
        $debtor = $this->qualifyColumn('debtor_user_id');
        $advertiser = $this->qualifyColumn('advertiser_user_id');

        return $query->where(function (Builder $debtors) use ($userId, $debtor, $advertiser): void {
            $debtors->where($debtor, $userId)
                ->orWhere(fn (Builder $historical) => $historical->whereNull($debtor)->where($advertiser, $userId));
        });
    }

    public function scopeBrokerDebts(Builder $query): Builder
    {
        return $query->where(fn (Builder $debtors) => $debtors->where('debtor_role', 'broker')->orWhereNull('debtor_role'));
    }

    public function scopeOutstanding(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'under_review', 'overdue', 'disputed'])
            ->whereColumn('amount_paid', '<', 'amount_total');
    }

    public function scopeRemindable(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'overdue'])
            ->whereColumn('amount_paid', '<', 'amount_total')
            ->whereNotExists(fn ($payment) => $payment->selectRaw('1')->from('property_payments')
                ->whereColumn('deal_financial_term_id', $this->qualifyColumn('deal_financial_term_id'))
                ->where('mode', 'platform_receivable')->whereIn('status', ['proof_submitted', 'under_review']));
    }

    public function scopeHasNonErasedDebtor(Builder $query): Builder
    {
        $debtor = $this->qualifyColumn('debtor_user_id');
        $advertiser = $this->qualifyColumn('advertiser_user_id');

        return $query->whereExists(fn ($user) => $user->selectRaw('1')->from('users')
            ->whereRaw("users.id = COALESCE($debtor, $advertiser)")
            ->where('account_status', '<>', User::STATUS_DELETED));
    }
}
