<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportModerationAction extends Model
{
    public const LIFT_NOTICE_TITLE = 'رُفع الإجراء';
    public const AUTOMATIC_KIND = 'automatic_moderation';

    protected $fillable = [
        'task_id', 'actor_user_id', 'user_id', 'property_id', 'property_image_id', 'listing_video_id', 'scope', 'reason',
        'expires_at', 'lifted_at', 'lifted_by_user_id',
        'restriction_kind', 'financial_receivable_id', 'lift_reason', 'listing_comment_id', 'advertiser_rating_id',
    ];

    protected $casts = ['expires_at' => 'datetime', 'lifted_at' => 'datetime', 'lifted_automatically' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function liftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'lifted_by_user_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(PropertyPlatformReceivable::class, 'financial_receivable_id');
    }

    public function scopeEffective(Builder $query): Builder
    {
        return $query->whereNull('lifted_at')
            ->where(fn (Builder $deadline) => $deadline->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
