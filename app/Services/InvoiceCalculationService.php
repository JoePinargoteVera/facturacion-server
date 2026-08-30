<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Billing\Calculation\BillingCalculationException;
use App\Domain\Billing\Calculation\InvoiceCalculationResult;
use App\Domain\Billing\Calculation\InvoiceCalculator;
use App\Models\Product;
use App\Models\Tax;

final readonly class InvoiceCalculationService
{
    public function __construct(private InvoiceCalculator $calculator) {}

    /** @param list<array<string, mixed>> $items */
    public function calculate(string $companyId, array $items, string $currency = 'USD'): InvoiceCalculationResult
    {
        $this->assertProductsBelongToCompany($companyId, $items);

        $taxIds = collect($items)->pluck('tax_id')->filter()
            ->map(static fn (mixed $id): string => (string) $id)->unique()->values();

        $taxes = Tax::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->whereIn('id', $taxIds)
            ->get()
            ->keyBy(static fn (Tax $tax): string => (string) $tax->id);

        if ($taxes->count() !== $taxIds->count()) {
            throw new BillingCalculationException('Uno de los impuestos no existe, esta inactivo o pertenece a otra empresa.');
        }

        $enrichedItems = array_map(function (array $item) use ($taxes): array {
            $taxId = isset($item['tax_id']) && $item['tax_id'] !== null ? (string) $item['tax_id'] : null;
            /** @var Tax|null $tax */
            $tax = $taxId ? $taxes->get($taxId) : null;

            return [
                ...$item,
                'tax_rate' => $tax?->percentage ?? '0',
                'tax_name' => $tax?->name,
                'tax_sri_code' => $tax?->sri_code,
            ];
        }, array_values($items));

        return $this->calculator->calculate($enrichedItems, $currency);
    }

    /** @param list<array<string, mixed>> $items */
    private function assertProductsBelongToCompany(string $companyId, array $items): void
    {
        $productIds = collect($items)->pluck('product_id')->filter()
            ->map(static fn (mixed $id): string => (string) $id)->unique()->values();

        if ($productIds->isEmpty()) {
            return;
        }

        $validProducts = Product::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->whereIn('id', $productIds)
            ->count();

        if ($validProducts !== $productIds->count()) {
            throw new BillingCalculationException('Uno de los productos no existe, esta inactivo o pertenece a otra empresa.');
        }
    }
}
