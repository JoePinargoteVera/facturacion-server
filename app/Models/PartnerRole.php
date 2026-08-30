<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PartnerRole extends Model
{
    use BelongsToCompany, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = ['active' => 'boolean'];

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Partner::withoutGlobalScopes()->whereKey($this->partner_id)->value('company_id');
    }
}
