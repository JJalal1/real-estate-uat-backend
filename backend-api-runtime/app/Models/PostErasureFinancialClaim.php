<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class PostErasureFinancialClaim extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $fillable = ['erasure_receipt_id', 'receivable_id', 'purpose', 'verification_digest', 'issued_at', 'expires_at'];

    protected $hidden = ['erasure_receipt_id', 'verification_digest', 'intent_digest'];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime', 'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'consumed_at' => 'datetime',
        ];
    }
}
