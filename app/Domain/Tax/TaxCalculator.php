<?php

declare(strict_types=1);

namespace App\Domain\Tax;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

final class TaxCalculator
{
    public function rate(mixed $value): BigDecimal
    {
        $rate = BigDecimal::of((string) ($value ?? 0))->toScale(4, RoundingMode::HalfUp);
        if ($rate->isNegative() || $rate->isGreaterThan('100')) {
            throw new InvalidArgumentException('La tasa tributaria debe estar entre 0 y 100.');
        }

        return $rate;
    }

    public function exclusiveAmount(BigDecimal $taxableBase, BigDecimal $rate): BigDecimal
    {
        return $taxableBase
            ->multipliedBy($rate)
            ->dividedBy('100', 8, RoundingMode::HalfUp)
            ->toScale(2, RoundingMode::HalfUp);
    }

    /** @return array{base: BigDecimal, tax: BigDecimal} */
    public function splitIncluded(BigDecimal $grossWithTax, BigDecimal $rate): array
    {
        if ($rate->isZero()) {
            return ['base' => $grossWithTax->toScale(2, RoundingMode::HalfUp), 'tax' => BigDecimal::zero()->toScale(2)];
        }

        $factor = BigDecimal::one()->plus($rate->dividedBy('100', 8, RoundingMode::HalfUp));
        $base = $grossWithTax->dividedBy($factor, 2, RoundingMode::HalfUp);

        return ['base' => $base, 'tax' => $grossWithTax->minus($base)->toScale(2, RoundingMode::HalfUp)];
    }
}
