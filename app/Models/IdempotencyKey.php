<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

final class IdempotencyKey extends Model
{
    use BelongsToCompany, HasUuids, MassPrunable;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected $casts = [
        'response_status' => 'integer',
        'response_headers' => 'array',
        'completed_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
    ];

    public function prunable(): Builder
    {
        return self::query()->where('expires_at', '<', now());
    }
}
