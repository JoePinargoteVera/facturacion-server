<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Models\Promotion;
use Carbon\CarbonImmutable;

interface PromotionSchedule
{
    public function matches(Promotion $promotion, CarbonImmutable $at): bool;
}
