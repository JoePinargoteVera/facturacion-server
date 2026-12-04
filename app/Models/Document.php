<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use Database\Factories\DocumentsFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Document extends Model
{
    /** @use HasFactory<DocumentsFactory> */
    use Auditable, BelongsToCompany, HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @var list<string> */
    protected array $auditIgnore = [
        'issued_snapshot',
        'sri_response',
    ];

    protected $casts = [
        'issue_date' => 'date',
        'due_date' => 'date',
        'payment_terms_days' => 'integer',
        'payment_schedule' => 'array',
        'sri_response' => 'array',
        'sri_authorization_date' => 'datetime',
        'inventory_applied_at' => 'datetime',
        'inventory_reversed_at' => 'datetime',
        'issued_snapshot' => 'array',
        'issued_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'is_final_consumer' => 'boolean',
        'is_pos' => 'boolean',
        'parked_at' => 'immutable_datetime',
        'discount_total' => 'decimal:2',
        'subtotal' => 'decimal:2',
        'tax_total' => 'decimal:2',
        'total' => 'decimal:2',
        'paid_amount' => 'decimal:2',
        'balance' => 'decimal:2',
        'credited_amount' => 'decimal:2',
        'credit_note_reference' => 'array',
        'credit_note_restock' => 'boolean',
        'credit_applied_at' => 'datetime',
    ];

    public function sriEnvironmentCode(): ?string
    {
        if ($this->access_key !== null) {
            return preg_match('/^[0-9]{23}([12])[0-9]{25}$/D', (string) $this->access_key, $matches) === 1
                ? $matches[1]
                : null;
        }

        return match (data_get($this->issued_snapshot, 'company.environment')) {
            'test' => '1',
            'prod' => '2',
            default => null,
        };
    }

    public function scopeInSriEnvironment(Builder $query, string $environmentCode): Builder
    {
        return $query->where(function (Builder $query) use ($environmentCode): void {
            $query->whereRaw('LENGTH(access_key) = 49 AND SUBSTR(access_key, 24, 1) = ?', [$environmentCode])
                ->orWhere(fn (Builder $legacy) => $legacy
                    ->whereNull('access_key')
                    ->where('issued_snapshot->company->environment', $environmentCode === '2' ? 'prod' : 'test'));
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(DigitalCertificate::class, 'certificate_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class);
    }

    public function issuedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DocumentItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function cashRegister(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class);
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function receivables(): HasMany
    {
        return $this->hasMany(Receivable::class)->orderBy('installment_number');
    }

    public function sriLogs(): HasMany
    {
        return $this->hasMany(SriLog::class);
    }

    public function sriProcess(): HasOne
    {
        return $this->hasOne(SriProcess::class);
    }

    public function emailDeliveries(): HasMany
    {
        return $this->hasMany(InvoiceEmailDelivery::class);
    }

    public function printEvents(): HasMany
    {
        return $this->hasMany(DocumentPrintEvent::class);
    }

    public function posRefunds(): HasMany
    {
        return $this->hasMany(PosRefund::class);
    }

    public function originalDocument(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_document_id');
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(self::class, 'original_document_id');
    }

    public function creditSettlements(): HasMany
    {
        return $this->hasMany(CreditNoteSettlement::class, 'credit_note_id');
    }

    public function linkedPosRefund(): BelongsTo
    {
        return $this->belongsTo(PosRefund::class, 'pos_refund_id');
    }
}
