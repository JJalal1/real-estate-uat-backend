<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentModerationEvent extends Model
{
    protected $guarded = [];
    protected $hidden = ['pending_fields', 'input_hash', 'expected_subject_hash'];
    protected function casts(): array
    {
        return ['rule_ids' => 'array', 'categories' => 'array', 'fields' => 'array',
            'pending_fields' => 'encrypted:array', 'catalog_revision' => 'integer', 'revision' => 'integer',
            'is_private' => 'boolean', 'resolved_at' => 'datetime'];
    }
    public function decisions() { return $this->hasMany(ContentModerationReviewDecision::class, 'event_id'); }
}
