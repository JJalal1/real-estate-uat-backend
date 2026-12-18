<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ModerationEnforcementSanction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id', 'violation_id', 'support_moderation_action_id', 'policy_revision', 'action', 'threshold',
        'basis_violation_ids', 'started_at', 'expires_at', 'basis_expires_at', 'ended_at', 'end_reason',
    ];

    protected $casts = [
        'basis_violation_ids' => 'array', 'started_at' => 'datetime',
        'expires_at' => 'datetime', 'basis_expires_at' => 'datetime', 'ended_at' => 'datetime',
    ];

    public function decision(): BelongsTo
    {
        return $this->belongsTo(SupportModerationAction::class, 'support_moderation_action_id');
    }

    public function violation(): BelongsTo
    {
        return $this->belongsTo(ModerationViolation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
