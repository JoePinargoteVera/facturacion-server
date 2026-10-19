<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Promotion extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = ['id'];

    protected $casts = [
        'active' => 'boolean', 'weekdays' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
        'value' => 'decimal:2', 'buy_quantity' => 'integer', 'get_quantity' => 'integer',
        'required_purchases' => 'integer', 'priority' => 'integer',
    ];

    public function festivity(): BelongsTo
    {
        return $this->belongsTo(Festivity::class);
    }
}
