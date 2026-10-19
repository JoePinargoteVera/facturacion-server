<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Festivity extends Model
{
    use BelongsToCompany, HasUuids;

    protected $guarded = ['id'];

    protected $casts = ['active' => 'boolean', 'starts_on' => 'date', 'ends_on' => 'date'];
}
