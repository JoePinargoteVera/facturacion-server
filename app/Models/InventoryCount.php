<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class InventoryCount extends Model
{
    use BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['company_id', 'warehouse_id', 'user_id', 'reason', 'lines', 'applied_at'];

    protected function casts(): array
    {
        return ['lines' => 'array', 'applied_at' => 'datetime'];
    }
}
