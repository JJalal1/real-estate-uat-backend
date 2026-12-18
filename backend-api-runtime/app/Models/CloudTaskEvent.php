<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CloudTaskEvent extends Model
{
    public function isVideo(): bool
    {
        return str_starts_with($this->kind, 'video.');
    }
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = [
        'delivery'=>'integer','attempts'=>'integer','payload'=>'array','due_at'=>'immutable_datetime','dispatch_after'=>'immutable_datetime',
        'sent_at'=>'immutable_datetime','lease_until'=>'immutable_datetime','finished_at'=>'immutable_datetime',
    ];
}
