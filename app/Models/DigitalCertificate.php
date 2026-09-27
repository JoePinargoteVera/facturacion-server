<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\DigitalCertificatesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DigitalCertificate extends Model
{
    /** @use HasFactory<DigitalCertificatesFactory> */
    use BelongsToCompany, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'expires_at' => 'date',
        'issued_at' => 'datetime',
        'is_active' => 'boolean',
        'full_chain' => 'boolean',
        'subject' => 'array',
        'issuer' => 'array',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
