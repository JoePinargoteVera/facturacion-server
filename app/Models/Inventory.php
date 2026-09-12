<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Inventory extends Model
{
    use BelongsToCompany, HasUuids;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'product_id',
        'warehouse_id',
        'stock',
        'reserved_stock',
        'min_stock',
        'average_unit_cost',
        'inventory_value',
        'cost_is_estimated',
        'cost_calculated_at',
    ];

    protected $casts = [
        'stock' => 'decimal:6',
        'reserved_stock' => 'decimal:6',
        'min_stock' => 'decimal:6',
        'average_unit_cost' => 'decimal:6',
        'inventory_value' => 'decimal:2',
        'cost_is_estimated' => 'boolean',
        'cost_calculated_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Product::withoutGlobalScopes()->whereKey($this->product_id)->value('company_id');
    }
}
