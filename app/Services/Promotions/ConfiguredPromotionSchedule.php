<?php

declare(strict_types=1);

namespace App\Services\Promotions;

use App\Contracts\PromotionSchedule;
use App\Models\Promotion;
use Carbon\CarbonImmutable;

final class ConfiguredPromotionSchedule implements PromotionSchedule
{
    public function matches(Promotion $promotion, CarbonImmutable $at): bool
    {
        if ($promotion->festivity_id) {
            $festival = $promotion->festivity;
            if (! $festival || ! $festival->active || $at->toDateString() < $festival->starts_on->toDateString() || $at->toDateString() > $festival->ends_on->toDateString()) {
                return false;
            }
        }
        $weekdays = $promotion->weekdays;
        if ($weekdays !== null && ! in_array($at->dayOfWeekIso, $weekdays, false)) {
            return false;
        }
        $time = $at->format('H:i:s');
        if ($promotion->time_from !== null && $promotion->time_to !== null) {
            // A window such as 22:00–02:00 crosses midnight.
            return $promotion->time_from <= $promotion->time_to
                ? $time >= $promotion->time_from && $time <= $promotion->time_to
                : $time >= $promotion->time_from || $time <= $promotion->time_to;
        }

        return ($promotion->time_from === null || $time >= $promotion->time_from)
            && ($promotion->time_to === null || $time <= $promotion->time_to);
    }
}
