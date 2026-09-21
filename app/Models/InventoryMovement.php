<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\InventoryMovementFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    /** @use HasFactory<InventoryMovementFactory> */
    use BelongsToCompany, HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'product_id',
        'warehouse_id',
        'type',
        'quantity',
        'quantity_before',
        'quantity_after',
        'unit_cost',
        'cost_total',
        'cost_source',
        'cost_is_estimated',
        'batch',
        'reason',
        'reference_id',
        'reference_type',
        'production_order_id',
        'movement_date',
    ];

    protected $casts = [
        'quantity' => 'decimal:6',
        'quantity_before' => 'decimal:6',
        'quantity_after' => 'decimal:6',
        'unit_cost' => 'decimal:6',
        'cost_total' => 'decimal:2',
        'cost_is_estimated' => 'boolean',
        'movement_date' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Product::withoutGlobalScopes()->whereKey($this->product_id)->value('company_id');
    }
}
