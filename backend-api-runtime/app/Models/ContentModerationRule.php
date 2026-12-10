<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentModerationRule extends Model
{
    protected $guarded = [];
    protected function casts(): array { return ['surfaces' => 'array', 'enabled' => 'boolean', 'evasion' => 'boolean', 'archived_at' => 'datetime']; }
}
