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
        $erased = self::query()->where('action', 'account.support_manager_erased')
            ->whereNotNull('target_user_id')->select('target_user_id');

        return $query->where(fn (Builder $actor) => $actor->whereNull('actor_user_id')->orWhereNotIn('actor_user_id', $erased))
            ->where(fn (Builder $target) => $target->whereNull('target_user_id')->orWhereNotIn('target_user_id', $erased));
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are immutable.'));
        static::deleting(fn () => throw new LogicException('Audit logs are immutable.'));
    }
}
