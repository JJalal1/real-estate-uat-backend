<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ListingComment extends Model
{
    protected $fillable = [
        'property_id','author_user_id','author_name_snapshot','body','status',
        'moderated_by_user_id','moderated_by_name_snapshot','moderation_reason','edited_at','moderated_at',
    ];

    protected function casts(): array
    {
        return ['edited_at'=>'datetime','moderated_at'=>'datetime'];
    }

    public function property(): BelongsTo { return $this->belongsTo(Property::class); }

    public function moderationActions(): HasMany
    {
        return $this->hasMany(SupportModerationAction::class);
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('listing_comments.status', 'visible')
            ->whereDoesntHave('moderationActions', fn (Builder $action) => $action->effective());
    }
}
