<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActive;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPrice extends Model
{
    use Auditable, BelongsToCompany, HasActive, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'product_id',
        'type',
        'price',
        'currency',
        'starts_at',
        'ends_at',
        'active',
    ];

    protected $casts = [
        'price' => 'decimal:6',
        'active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Product::withoutGlobalScopes()->whereKey($this->product_id)->value('company_id');
    }
}
