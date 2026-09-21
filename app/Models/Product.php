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
    use Auditable, BelongsToCompany, HasActive, HasFactory, HasUuids;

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
        'base_unit_id',
        'track_inventory',
        'allow_fractional_quantity',
        'track_batches',
        'track_expiration',
        'track_serial_numbers',
        'active',
        'default_discount_percent',
        'tax_id',
        'tax_included',
        'metadata',
    ];

    protected $casts = [
        'active' => 'boolean',
        'track_inventory' => 'boolean',
        'allow_fractional_quantity' => 'boolean',
        'track_batches' => 'boolean',
        'track_expiration' => 'boolean',
        'track_serial_numbers' => 'boolean',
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

    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(UnitOfMeasure::class, 'base_unit_id');
    }

    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }

    public function tracksInventory(): bool
    {
        return $this->type !== 'service' && (bool) ($this->track_inventory ?? true);
    }

    public function productionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class);
    }

    public function canBeTransformationSource(): bool
    {
        return $this->type === 'raw_material' && $this->tracksInventory();
    }

    public function prices(): HasMany
    {
        return $this->hasMany(ProductPrice::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderByDesc('is_primary')->orderBy('sort_order')->orderBy('created_at');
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

    function suppliers() {
        return $this->belongsToMany(Partner::class, 'product_partner')
        ->where('partner.type','supplier')->whitTimestamp();
    }
}
