<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InfrastructureRecord extends Model
{
    protected $guarded=[];
    protected $hidden=['receipt_path','receipt_disk'];
    public function provider() { return $this->belongsTo(InfrastructureProvider::class,'provider_id'); }
    protected function casts(): array { return ['cost'=>'decimal:8','credit'=>'decimal:8','invoice_due'=>'decimal:8','paid'=>'decimal:8','quantity'=>'decimal:8','details'=>'array','estimated'=>'boolean','period_start'=>'date:Y-m-d','period_end'=>'date:Y-m-d','occurred_at'=>'datetime','source_updated_at'=>'datetime']; }
}
