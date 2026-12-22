<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InfrastructureProvider extends Model
{
    protected $guarded=[];
    protected function casts(): array { return ['last_synced_at'=>'datetime','last_usage_at'=>'datetime','last_cost_at'=>'datetime']; }
}
