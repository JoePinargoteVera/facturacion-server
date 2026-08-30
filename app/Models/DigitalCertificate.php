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
        'is_active' => 'boolean',
        'full_chain' => 'boolean',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
