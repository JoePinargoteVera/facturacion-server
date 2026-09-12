<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PosSuspendedSale extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected $casts = [
        'items' => 'array',
        'is_final_consumer' => 'boolean',
        'total' => 'decimal:2',
        'parked_at' => 'immutable_datetime',
    ];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function cashSession(): BelongsTo
    {
        return $this->belongsTo(CashSession::class);
    }
}
