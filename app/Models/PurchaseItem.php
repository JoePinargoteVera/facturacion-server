<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PurchaseItem extends Model
{
    use BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:6', 'returned_quantity' => 'decimal:6', 'unit_cost' => 'decimal:6',
        'discount' => 'decimal:2', 'tax_rate' => 'decimal:4', 'subtotal' => 'decimal:2',
        'tax_total' => 'decimal:2', 'total' => 'decimal:2',
        'expires_on' => 'date',
    ];

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Purchase::withoutGlobalScopes()->whereKey($this->purchase_id)->value('company_id');
    }
}
