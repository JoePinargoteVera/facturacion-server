<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActive;
use Database\Factories\TaxesFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Tax extends Model
{
    /** @use HasFactory<TaxesFactory> */
    use Auditable, BelongsToCompany, HasActive, HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $fillable = [
        'id',
        'company_id',
        'name',
        'percentage',
        'sri_code',
        'active',
    ];

    protected $casts = [
        'percentage' => 'decimal:2',
        'active' => 'boolean',
    ];
}
