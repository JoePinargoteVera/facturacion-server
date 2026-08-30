<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\DocumentItemsFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentItem extends Model
{
    /** @use HasFactory<DocumentItemsFactory> */
    use BelongsToCompany, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'quantity' => 'decimal:6',
        'source_unit_price' => 'decimal:6',
        'source_discount' => 'decimal:2',
        'tax_included' => 'boolean',
        'unit_price' => 'decimal:6',
        'discount' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'tax_rate' => 'decimal:4',
        'tax_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'unit_cost_snapshot' => 'decimal:6',
        'cost_total_snapshot' => 'decimal:2',
        'cost_snapshot_estimated' => 'boolean',
        'cost_snapshot_at' => 'datetime',
    ];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function tax(): BelongsTo
    {
        return $this->belongsTo(Tax::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Document::withoutGlobalScopes()->whereKey($this->document_id)->value('company_id');
    }
}
