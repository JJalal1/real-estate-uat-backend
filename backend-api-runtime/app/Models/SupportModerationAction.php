<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SupportModerationAction extends Model
{
    public const LIFT_NOTICE_TITLE = 'رُفع الإجراء';

    protected $fillable = [
        'task_id', 'actor_user_id', 'user_id', 'property_id', 'scope', 'reason',
        'expires_at', 'lifted_at', 'lifted_by_user_id', 'lift_reason', 'property_title_snapshot',
    ];

    protected $casts = ['expires_at' => 'datetime', 'lifted_at' => 'datetime'];

    public function scopeEffective(Builder $query): Builder
    {
        return $query->whereNull('lifted_at')
            ->where(fn (Builder $deadline) => $deadline->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
