<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\WarehousesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    /** @use HasFactory<WarehousesFactory> */
    use BelongsToCompany, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'company_id',
        'name',
        'active',
    ];
}
