<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InfrastructureInvitation extends Model
{
    public $incrementing=false;
    protected $keyType='string';
    protected $guarded=[];
    protected $hidden=['token_hash','iap_subject'];
    protected function casts(): array { return ['expires_at'=>'datetime','consumed_at'=>'datetime','revoked_at'=>'datetime','claim_owner'=>'boolean','attempts'=>'integer']; }
}
