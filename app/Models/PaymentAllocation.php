<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PaymentAllocation extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class);
    }

    public function payable(): BelongsTo
    {
        return $this->belongsTo(Payable::class);
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function reversedAllocation(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_allocation_id');
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Payment::withoutGlobalScopes()->whereKey($this->payment_id)->value('company_id')
            ?? ($this->receivable_id ? Receivable::withoutGlobalScopes()->whereKey($this->receivable_id)->value('company_id') : null)
            ?? ($this->payable_id ? Payable::withoutGlobalScopes()->whereKey($this->payable_id)->value('company_id') : null)
            ?? ($this->document_id ? Document::withoutGlobalScopes()->whereKey($this->document_id)->value('company_id') : null);
    }
}
