<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use LogicException;

class AuditLog extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected function casts(): array { return ['metadata'=>'array','created_at'=>'datetime']; }

    public function scopeWithoutErasedStaff(Builder $query): Builder
    {
        $erased = self::erasedSupportAccounts();

        return $query->where(fn (Builder $actor) => $actor->whereNull('actor_user_id')->orWhereNotIn('actor_user_id', $erased))
            ->where(fn (Builder $target) => $target->whereNull('target_user_id')->orWhereNotIn('target_user_id', $erased));
    }

    private static function erasedSupportAccounts(): Builder
    {
        return self::query()->where('action', 'account.support_manager_erased')
            ->whereNotNull('target_user_id')->select('target_user_id');
    }

    public static function isErasedSupportAccount(?int $userId): bool
    {
        if ($userId === null) return false;
        $attributes = request()->attributes;
        if (!$attributes->has('erased_support_account_ids')) {
            $attributes->set('erased_support_account_ids', self::erasedSupportAccounts()->pluck('target_user_id')->flip()->all());
        }
        return isset($attributes->get('erased_support_account_ids')[$userId]);
    }

    public static function visibleNameSnapshot(?int $userId, ?string $name): ?string
    {
        return self::isErasedSupportAccount($userId) ? null : $name;
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit logs are immutable.'));
    }
}
