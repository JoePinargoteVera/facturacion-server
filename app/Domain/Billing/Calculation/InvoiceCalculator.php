<?php

declare(strict_types=1);

namespace App\Domain\Billing\Calculation;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;

final class InvoiceCalculator
{
    private const MAX_DOCUMENT_TOTAL = '9999999999999999.99';

    /**
     * @param  list<array<string, mixed>>  $items
     */
    public function calculate(array $items, string $currency = 'USD'): InvoiceCalculationResult
    {
        if ($items === []) {
            throw new BillingCalculationException('La factura debe contener al menos una linea.');
        }

        $lines = [];
        $grossSubtotal = $this->zeroMoney();
        $discountTotal = $this->zeroMoney();
        $subtotal = $this->zeroMoney();
        $taxTotal = $this->zeroMoney();
        $total = $this->zeroMoney();
        $taxGroups = [];

        foreach (array_values($items) as $index => $item) {
            $line = $this->calculateLine($item, $index);
            $lines[] = $line;

            $grossSubtotal = $grossSubtotal->plus($line->grossSubtotal);
            $discountTotal = $discountTotal->plus($line->discount);
            $subtotal = $subtotal->plus($line->subtotal);
            $taxTotal = $taxTotal->plus($line->taxAmount);
            $total = $total->plus($line->total);

            $groupKey = ($line->taxId ?? 'none').'|'.$line->taxRate.'|'.($line->taxSriCode ?? '');
            if (! isset($taxGroups[$groupKey])) {
                $taxGroups[$groupKey] = [
                    'tax_id' => $line->taxId,
                    'name' => $line->taxName,
                    'sri_code' => $line->taxSriCode,
                    'rate' => $line->taxRate,
                    'base' => $this->zeroMoney(),
                    'amount' => $this->zeroMoney(),
                ];
            }

            $taxGroups[$groupKey]['base'] = $taxGroups[$groupKey]['base']->plus($line->subtotal);
            $taxGroups[$groupKey]['amount'] = $taxGroups[$groupKey]['amount']->plus($line->taxAmount);
        }

        if ($total->isGreaterThan(self::MAX_DOCUMENT_TOTAL)) {
            throw new BillingCalculationException('El total de la factura excede el limite monetario soportado.');
        }

        $taxes = array_values(array_map(
            static fn (array $group): array => [
                'tax_id' => $group['tax_id'],
                'name' => $group['name'],
                'sri_code' => $group['sri_code'],
                'rate' => (string) $group['rate'],
                'base' => (string) $group['base']->toScale(2, RoundingMode::HalfUp),
                'amount' => (string) $group['amount']->toScale(2, RoundingMode::HalfUp),
            ],
            $taxGroups,
        ));

        return new InvoiceCalculationResult(
            lines: $lines,
            grossSubtotal: (string) $grossSubtotal->toScale(2, RoundingMode::HalfUp),
            discountTotal: (string) $discountTotal->toScale(2, RoundingMode::HalfUp),
            subtotal: (string) $subtotal->toScale(2, RoundingMode::HalfUp),
            taxTotal: (string) $taxTotal->toScale(2, RoundingMode::HalfUp),
            total: (string) $total->toScale(2, RoundingMode::HalfUp),
            taxes: $taxes,
            currency: strtoupper($currency),
        );
    }

    /** @param array<string, mixed> $item */
    private function calculateLine(array $item, int $index): InvoiceLineResult
    {
        try {
            $quantity = $this->decimal($item['quantity'] ?? null)->toScale(6, RoundingMode::HalfUp);
            $sourceUnitPrice = $this->decimal($item['unit_price'] ?? null)->toScale(6, RoundingMode::HalfUp);
            $sourceDiscount = $this->money($item['discount'] ?? '0');
            $taxRate = $this->decimal($item['tax_rate'] ?? '0')->toScale(4, RoundingMode::HalfUp);
        } catch (MathException) {
            throw new BillingCalculationException('La linea '.($index + 1).' contiene un valor decimal invalido.');
        }

        if ($quantity->isLessThanOrEqualTo(0)) {
            throw new BillingCalculationException('La cantidad de la linea '.($index + 1).' debe ser mayor que cero.');
        }

        if ($sourceUnitPrice->isNegative() || $sourceDiscount->isNegative()) {
            throw new BillingCalculationException('Los importes de la linea '.($index + 1).' no pueden ser negativos.');
        }

        if ($taxRate->isNegative() || $taxRate->isGreaterThan('100')) {
            throw new BillingCalculationException('La tasa tributaria de la linea '.($index + 1).' no es valida.');
        }

        $sourceGross = $this->money($quantity->multipliedBy($sourceUnitPrice));
        if ($sourceDiscount->isGreaterThan($sourceGross)) {
            throw new BillingCalculationException('El descuento de la linea '.($index + 1).' no puede superar su importe bruto.');
        }

        $taxIncluded = (bool) ($item['tax_included'] ?? false);
        $factor = BigDecimal::one()->plus($taxRate->dividedBy('100', 8, RoundingMode::HalfUp));
        $sourceNet = $sourceGross->minus($sourceDiscount)->toScale(2, RoundingMode::HalfUp);

        if ($taxIncluded && ! $taxRate->isZero()) {
            $unitPrice = $sourceUnitPrice->dividedBy($factor, 6, RoundingMode::HalfUp);
            $lineSubtotal = $sourceNet->dividedBy($factor, 2, RoundingMode::HalfUp);
            $normalizedGross = $this->money($quantity->multipliedBy($unitPrice));

            if ($normalizedGross->isLessThan($lineSubtotal)) {
                $lineSubtotal = $normalizedGross;
            }

            $discount = $normalizedGross->minus($lineSubtotal)->toScale(2, RoundingMode::HalfUp);
            $lineTax = $sourceNet->minus($lineSubtotal)->toScale(2, RoundingMode::HalfUp);
            $lineTotal = $sourceNet;
        } else {
            $unitPrice = $sourceUnitPrice;
            $normalizedGross = $sourceGross;
            $discount = $sourceDiscount;
            $lineSubtotal = $normalizedGross->minus($discount)->toScale(2, RoundingMode::HalfUp);
            $lineTax = $this->money(
                $lineSubtotal->multipliedBy($taxRate)->dividedBy('100', 8, RoundingMode::HalfUp),
            );
            $lineTotal = $lineSubtotal->plus($lineTax)->toScale(2, RoundingMode::HalfUp);
        }

        return new InvoiceLineResult(
            index: $index,
            productId: $this->nullableString($item['product_id'] ?? null),
            taxId: $this->nullableString($item['tax_id'] ?? null),
            description: trim((string) ($item['description'] ?? '')),
            taxIncluded: $taxIncluded,
            quantity: (string) $quantity,
            sourceUnitPrice: (string) $sourceUnitPrice,
            sourceDiscount: (string) $sourceDiscount,
            unitPrice: (string) $unitPrice->toScale(6, RoundingMode::HalfUp),
            discount: (string) $discount,
            grossSubtotal: (string) $normalizedGross,
            subtotal: (string) $lineSubtotal,
            taxRate: (string) $taxRate,
            taxAmount: (string) $lineTax,
            total: (string) $lineTotal,
            taxName: $this->nullableString($item['tax_name'] ?? null),
            taxSriCode: $this->nullableString($item['tax_sri_code'] ?? null),
        );
    }

    private function decimal(mixed $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }

        if (! is_int($value) && ! is_float($value) && ! is_string($value)) {
            throw new BillingCalculationException('Valor decimal invalido.');
        }

        return BigDecimal::of((string) $value);
    }

    private function money(mixed $value): BigDecimal
    {
        return $this->decimal($value)->toScale(2, RoundingMode::HalfUp);
    }

    private function zeroMoney(): BigDecimal
    {
        return BigDecimal::zero()->toScale(2);
    }

    private function nullableString(mixed $value): ?string
    {
        $normalized = trim((string) ($value ?? ''));

        return $normalized === '' ? null : $normalized;
    }
}
