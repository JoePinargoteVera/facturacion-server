<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Product extends Model
{
    /** @use HasFactory<\Database\Factories\ProductsFactory> */
    use HasFactory, Auditable;

    public $incrementing = false;

    protected $fillable = [
        'id',
        'name',
        'description',
        'sku',
        'category_id',
        'type',
        'active',
        'type',
        'default_discount_percent',
        'tax_id',
        'tax_included',
        'metadata',
        'barcode'
    ];

    protected $keyType = 'string';

    protected $guarded = [];


}
