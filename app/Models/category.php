<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasActive;
use Database\Factories\CategoriesFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Category extends Model
{
    /** @use HasFactory<CategoriesFactory> */
    use Auditable, BelongsToCompany, HasActive, HasFactory, HasUuids;

    protected $fillable = [
        'name',
        'description',
        'active',
    ];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
