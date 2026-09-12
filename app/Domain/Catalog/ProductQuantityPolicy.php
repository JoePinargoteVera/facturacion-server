<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Models\Product;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use RuntimeException;

final class ProductQuantityPolicy
{
    public const SCALE = 6;

    private const MAX_QUANTITY = '999999999999.999999';

    public function normalize(Product $product, mixed $value, string $label = 'La cantidad'): BigDecimal
    {
        try {
            $quantity = BigDecimal::of((string) $value)->toScale(self::SCALE, RoundingMode::Unnecessary);
        } catch (MathException) {
            throw new RuntimeException("{$label} debe ser un decimal válido con hasta seis posiciones.");
        }

        if ($quantity->isLessThanOrEqualTo(0)) {
            throw new RuntimeException("{$label} debe ser mayor a cero.");
        }

        if ($quantity->isGreaterThan(self::MAX_QUANTITY)) {
            throw new RuntimeException("{$label} excede el máximo soportado.");
        }

        if (! $product->allow_fractional_quantity
            && ! $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down))) {
            throw new RuntimeException("{$label} debe ser entera para {$product->name}.");
        }

        return $quantity;
    }

    public function normalizeNonNegative(Product $product, mixed $value, string $label): BigDecimal
    {
        try {
            $quantity = BigDecimal::of((string) $value)->toScale(self::SCALE, RoundingMode::Unnecessary);
        } catch (MathException) {
            throw new RuntimeException("{$label} debe ser un decimal válido con hasta seis posiciones.");
        }

        if ($quantity->isNegative()) {
            throw new RuntimeException("{$label} no puede ser negativa.");
        }

        if ($quantity->isGreaterThan(self::MAX_QUANTITY)) {
            throw new RuntimeException("{$label} excede el máximo soportado.");
        }

        if (! $product->allow_fractional_quantity
            && ! $quantity->isEqualTo($quantity->toScale(0, RoundingMode::Down))) {
            throw new RuntimeException("{$label} debe ser entera para {$product->name}.");
        }

        return $quantity;
    }
}
