<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class InventoryLot extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = [];

    protected $casts = ['expires_on' => 'date', 'quantity' => 'decimal:6'];
}
