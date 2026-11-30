<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportReportGroup extends Model
{
    protected $fillable = ['reported_user_id', 'closed_at'];

    protected $casts = ['closed_at' => 'datetime'];

    public function reports(): HasMany
    {
        return $this->hasMany(SupportCase::class, 'report_group_id');
    }
}
