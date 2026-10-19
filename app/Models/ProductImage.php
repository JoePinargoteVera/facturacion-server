<?php

declare(strict_types=1);

namespace App\Models;

use App\Contracts\ObjectStorage;
use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class ProductImage extends Model
{
    use BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['is_primary' => 'boolean', 'sort_order' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function getUrlAttribute(): string
    {
        return app(ObjectStorage::class)->publicUrl('public_images', $this->path);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Product::withoutGlobalScopes()->whereKey($this->product_id)->value('company_id');
    }
}
