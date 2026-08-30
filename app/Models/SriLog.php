<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Database\Factories\SriLogsFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SriLog extends Model
{
    /** @use HasFactory<SriLogsFactory> */
    use BelongsToCompany, HasFactory;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    public function tenantCompanyIdForCreation(): ?string
    {
        return Document::withoutGlobalScopes()->whereKey($this->document_id)->value('company_id');
    }
}
