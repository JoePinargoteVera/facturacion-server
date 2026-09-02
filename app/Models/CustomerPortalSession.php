<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CustomerPortalSession extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $hidden = [
        'verification_token_hash',
        'access_token_hash',
    ];

    protected function casts(): array
    {
        return [
            'verification_expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'session_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }
}
