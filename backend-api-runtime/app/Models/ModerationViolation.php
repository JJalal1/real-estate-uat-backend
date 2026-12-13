<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ModerationViolation extends Model
{
    public $timestamps = false;
    protected $guarded = [];
    protected $hidden = ['fingerprint', 'content_fingerprint'];

    protected function casts(): array
    {
        return [
            'catalog_revision' => 'integer', 'rules_version' => 'integer',
            'points' => 'integer', 'published_evidence' => 'boolean',
            'confirmed_at' => 'datetime', 'expires_at' => 'datetime',
            'voided_at' => 'datetime', 'enforcement_checked_at' => 'datetime',
            'enforcement_review_pending_at' => 'datetime',
        ];
    }

    public function scopeCountable(Builder $query): Builder
    {
        return $query->whereNull('voided_at')->where('expires_at', '>', now())->where('points', '>', 0);
    }
}
