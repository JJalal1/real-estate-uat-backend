<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ContentModerationCatalog extends Model
{
    protected $guarded = [];
    protected function casts(): array { return ['revision' => 'integer', 'surfaces' => 'array', 'policies' => 'array']; }
}
