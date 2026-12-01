<?php

namespace App\Services;

use App\Models\Property;
use App\Models\PropertyPlatformReceivable;
use App\Models\SupportModerationAction;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ExecutiveAccountRestrictionService
{
    public const KINDS = ['publication', 'debt_payment_only', 'account_temporary', 'permanent'];
    private const PAID_REASON = 'اعتُمد سداد كامل المستحق المرتبط بالإجراء.';

    public function __construct(
        private readonly AuditLogService $audit,
        private readonly UserNotificationService $notifications,
    ) {}

    public function index(User $actor, array $filters): array
    {
        $this->authorizeExecutive($actor);
        $query = SupportModerationAction::query()->whereIn('scope', ['publication', 'account'])
            ->with($this->detailsRelations());

        if (!empty($filters['user_id'])) $query->where('user_id', $filters['user_id']);
        if (!empty($filters['scope'])) $query->where('scope', $filters['scope']);
        if (!empty($filters['kind'])) {
            $query->where(function (Builder $kind) use ($filters): void {
                if ($filters['kind'] === 'account_suspension') {
                    $kind->whereIn('restriction_kind', ['account_temporary', 'debt_payment_only']);
                } else {
                    $kind->where('restriction_kind', $filters['kind']);
                }
                if (in_array($filters['kind'], ['account_suspension', 'account_temporary', 'permanent'], true)) {
                    $kind->orWhere(fn (Builder $legacy) => $legacy->whereNull('restriction_kind')->where('scope', 'account')
                        ->whereNull('expires_at', 'and', $filters['kind'] !== 'permanent'));
                }
            });
        }
        if (array_key_exists('active', $filters)) {
            if ($filters['active']) {
                $query->effective();
            } else {
                $query->where(fn (Builder $row) => $row->whereNotNull('lifted_at')->orWhere('expires_at', '<=', now()));
            }
        }
        if (!empty($filters['search'])) {
            $term = '%'.trim($filters['search']).'%';
            $query->whereHas('user', fn (Builder $user) => $user->whereLike('name', $term));
        }

        $page = $query->latest('id')->paginate($filters['per_page'] ?? 30);
        return [
            'data' => $page->getCollection()->map(fn (SupportModerationAction $row) => $this->data($row)),
            'meta' => ['total' => $page->total(), 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ];
    }

    public function apply(User $actor, User $target, array $values, Request $request): array
    {
        $this->authorizeExecutive($actor);
        return DB::transaction(function () use ($actor, $target, $values, $request): array {
            $kind = $values['kind'];
            $user = User::query()->lockForUpdate()->findOrFail($target->id);
            abort_if((int) $actor->id === (int) $user->id || $user->is_platform_owner || $user->hasRole('super_admin'), 403);
            abort_if($user->account_status === User::STATUS_DELETED, 409, 'الحساب محذوف.');
            $due = isset($values['receivable_id'])
                ? PropertyPlatformReceivable::query()->lockForUpdate()->findOrFail($values['receivable_id'])
                : null;

            if ($due) {
                abort_unless(in_array($kind, ['publication', 'debt_payment_only'], true)
                    && $due->debtorId() === (int) $user->id
                    && PropertyPlatformReceivable::query()->whereKey($due->id)->outstanding()->exists(), 422,
                    'اختر مستحقًا قائمًا يخص هذا الحساب.');
            }
            if ($kind === 'debt_payment_only') {
                abort_unless($due && $user->isActive(), 422, 'يتطلب الإيقاف المالي حسابًا فعالًا ومستحقًا قائمًا.');
            }

            $scope = $kind === 'publication' ? 'publication' : 'account';
            $active = $user->moderationActions()->where('scope', $scope)->effective()->first();
            abort_if($active, 409, 'يوجد إجراء قائم بهذا النطاق على الحساب.');

            $restriction = SupportModerationAction::query()->create([
                'actor_user_id' => $actor->id,
                'user_id' => $user->id,
                'scope' => $scope,
                'restriction_kind' => $kind,
                'financial_receivable_id' => $due?->id,
                'reason' => $values['reason'],
                'expires_at' => isset($values['duration_days']) ? now()->addDays($values['duration_days']) : null,
            ]);

            $archived = 0;
            if ($kind === 'permanent') {
                $archived = Property::query()->where('user_id', $user->id)->where('status', '!=', 'archived')
                    ->update(['status' => 'archived', 'updated_at' => now()]);
            }
            $this->audit->record($actor, 'admin.account_restriction_applied', $restriction, [
                'kind' => $kind, 'reason' => $restriction->reason, 'receivable_id' => $due?->id,
                'archived_listings' => $archived,
                'before' => ['restriction_status' => 'none'],
                'after' => ['restriction_status' => 'active', 'kind' => $kind, 'expires_at' => $restriction->expires_at?->toIso8601String()],
            ], $request, $user->id);
            $noticeTitle = match ($kind) {
                'publication' => 'إيقاف النشر',
                'account_temporary' => 'تم إيقاف حسابك مؤقتًا',
                default => 'إجراء على الحساب',
            };
            $this->notifications->create($user->id, 'support_moderation',
                $noticeTitle, 'افتح تفاصيل القرار لمعرفة السبب.',
                'support_moderation', $restriction->id, [
                    'restriction_id' => $restriction->id, 'receivable_id' => $due?->id, 'kind' => $kind, 'scope' => $scope,
                ]);
            if ($scope === 'account') PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();

            return $this->data($restriction);
        }, 3);
    }

    public function lift(User $actor, SupportModerationAction $restriction, string $reason, Request $request): array
    {
        $this->authorizeExecutive($actor);
        return DB::transaction(function () use ($actor, $restriction, $reason, $request): array {
            $row = SupportModerationAction::query()->whereIn('scope', ['publication', 'account'])
                ->lockForUpdate()->findOrFail($restriction->id);
            if (!$row->lifted_at) $this->completeLift($row, $actor, $reason, 'admin.account_restriction_lifted', $request);

            return $this->data($row);
        }, 3);
    }

    /** Called only after full approval, with the receivable already locked by the payment transaction. */
    public function liftPaid(PropertyPlatformReceivable $due, User $actor): void
    {
        if ($due->status !== 'paid' || $due->amount_paid < $due->amount_total) return;

        $restrictions = SupportModerationAction::query()->where('user_id', $due->debtorId())
            ->where('financial_receivable_id', $due->id)->whereIn('restriction_kind', ['publication', 'debt_payment_only'])
            ->effective()->lockForUpdate()->get();
        foreach ($restrictions as $row) {
            $this->completeLift($row, $actor, self::PAID_REASON, 'admin.account_restriction_paid');
        }
    }

    public function outstandingFor(User $actor, User $target): array
    {
        $this->authorizeExecutive($actor);
        return PropertyPlatformReceivable::query()->owedBy($target->id)->outstanding()->latest('id')->limit(100)->get()
            ->map(fn (PropertyPlatformReceivable $due) => [
                'id' => $due->id,
                'reference' => $due->reference,
                'remaining_amount' => round(max(0, $due->amount_total - $due->amount_paid), 2),
                'currency' => $due->currency,
                'debtor_role' => $due->debtorRole(),
            ])->all();
    }

    private function completeLift(SupportModerationAction $row, User $actor, string $reason, string $event, ?Request $request = null): void
    {
        $row->forceFill([
            'lifted_at' => now(), 'lifted_by_user_id' => $actor->id, 'lift_reason' => $reason,
            'lifted_automatically' => $event === 'admin.account_restriction_paid',
        ])->save();
        $this->audit->record($actor, $event, $row, [
            'reason' => $reason, 'receivable_id' => $row->financial_receivable_id,
            'before' => ['restriction_status' => 'active', 'kind' => $row->restriction_kind],
            'after' => ['restriction_status' => 'lifted', 'kind' => $row->restriction_kind],
        ], $request, $row->user_id);
        $this->notifications->create($row->user_id, 'support_moderation', SupportModerationAction::LIFT_NOTICE_TITLE,
            'افتح تفاصيل القرار لمعرفة السبب.', 'support_moderation', $row->id, ['restriction_id' => $row->id, 'scope' => $row->scope]);
        if ($row->scope === 'account') PropertyDiscoveryFilterService::refreshNearbyVisibilityAfterCommit();
    }

    private function data(SupportModerationAction $row): array
    {
        $row->loadMissing($this->detailsRelations());
        $due = $row->receivable;
        return [
            'id' => $row->id,
            'user_id' => $row->user_id,
            'user_name' => $row->user?->name,
            'scope' => $row->scope,
            'kind' => $row->restriction_kind ?? ($row->expires_at ? 'account_temporary' : 'permanent'),
            'reason' => $row->reason,
            'receivable_id' => $due?->id,
            'receivable_reference' => $due?->reference,
            'receivable_status' => $due?->status,
            'receivable_awaiting_review' => $due?->pending_receipt_id !== null,
            'receivable_amount_paid' => $due?->amount_paid,
            'receivable_remaining_amount' => $due ? round(max(0, $due->amount_total - $due->amount_paid), 2) : null,
            'receivable_currency' => $due?->currency,
            'created_at' => $row->created_at?->toIso8601String(),
            'expires_at' => $row->expires_at?->toIso8601String(),
            'lifted_at' => $row->lifted_at?->toIso8601String(),
            'actor_name' => $row->actor?->name,
            'lifted_by_name' => $row->liftedBy?->name,
            'lift_reason' => $row->lift_reason,
            'automatically_lifted' => (bool) $row->lifted_automatically,
            'active' => !$row->lifted_at && (!$row->expires_at || $row->expires_at->isFuture()),
        ];
    }

    private function detailsRelations(): array
    {
        return ['user:id,name', 'actor:id,name', 'liftedBy:id,name', 'receivable' => fn ($due) => $due->addSelect([
            'pending_receipt_id' => DB::table('property_payments')->select('id')
                ->whereColumn('deal_financial_term_id', 'property_platform_receivables.deal_financial_term_id')
                ->where('mode', 'platform_receivable')->whereIn('status', ['proof_submitted', 'under_review'])
                ->latest('id')->limit(1),
        ])];
    }

    private function authorizeExecutive(User $actor): void
    {
        abort_unless($actor->isActive() && ($actor->is_platform_owner || $actor->hasRole('super_admin')), 403);
    }
}
