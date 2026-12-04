<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CreditNoteSettlement extends Model
{
    use Auditable, BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['amount' => 'decimal:2', 'processed_at' => 'immutable_datetime'];

    public function creditNote(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'credit_note_id');
    }

    public function receivable(): BelongsTo
    {
        return $this->belongsTo(Receivable::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Document::withoutGlobalScopes()->whereKey($this->credit_note_id)->value('company_id');
    }
}
