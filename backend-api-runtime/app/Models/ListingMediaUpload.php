<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ListingMediaUpload extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $hidden = ['session_uri','generation','original_path','actor_id','draft_id'];
    protected $casts = ['session_uri'=>'encrypted','expires_at'=>'immutable_datetime'];

    public function stagingPath(): string
    {
        return 'listing-intake/'.$this->id;
    }

    public function statusData(): array
    {
        return ['key'=>$this->image_key, 'status'=>$this->state, 'size'=>$this->size,
            'sha256'=>$this->sha256, 'mime'=>$this->mime, 'expires_at'=>$this->expires_at->toISOString(),
            'failure'=>$this->failure];
    }
}
