<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

final class ModerationEnforcementPolicy extends Model
{
    protected $primaryKey = 'revision';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['revision', 'rules_revision', 'rules', 'enabled', 'emergency_stopped', 'actor_user_id', 'change_kind', 'reason', 'created_at'];

    protected $casts = [
        'revision' => 'integer', 'rules_revision' => 'integer', 'rules' => 'array', 'enabled' => 'boolean',
        'emergency_stopped' => 'boolean', 'actor_user_id' => 'integer', 'created_at' => 'immutable_datetime',
    ];

    protected static function booted(): void
    {
        $immutable = static fn () => throw new LogicException('Moderation enforcement policy history is immutable.');
        static::updating($immutable);
        static::deleting($immutable);
    }
}
