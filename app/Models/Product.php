<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActive;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Product extends Model
{
    use HasFactory, HasActive, Auditable, HasUuids, BelongsToCompany;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'name',
        'description',
        'sku',
        'barcode',
        'category_id',
        'type',
        'active',
        'default_discount_percent',
        'tax_id',
        'tax_included',
        'metadata',
    ];

    protected $casts = [
        'active' => 'boolean',
        'tax_included' => 'boolean',
        'default_discount_percent' => 'decimal:2',
        'metadata' => 'array',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function latestPrice(): HasOne
    {
        return $this->hasOne(ProductPrice::class)->latest('created_at');
    }

    public function costs(): HasMany
    {
        return $this->hasMany(ProductCost::class);
    }

    public function latestCost(): HasOne
    {
        return $this->hasOne(ProductCost::class)->latest('created_at');
    }
}
