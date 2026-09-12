<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Billing\Calculation\BillingCalculationException;
use App\Domain\Billing\Calculation\InvoiceCalculationResult;
use App\Domain\Billing\Calculation\InvoiceCalculator;
use App\Domain\Catalog\ProductQuantityPolicy;
use App\Models\Product;
use App\Models\Tax;
use Illuminate\Support\Collection;

final readonly class InvoiceCalculationService
{
    public function __construct(
        private InvoiceCalculator $calculator,
        private ProductQuantityPolicy $quantities,
    ) {}

    /** @param list<array<string, mixed>> $items */
    public function calculate(string $companyId, array $items, string $currency = 'USD'): InvoiceCalculationResult
    {
        $products = $this->productsForCompany($companyId, $items);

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

        $enrichedItems = array_map(function (array $item) use ($taxes, $products): array {
            $taxId = isset($item['tax_id']) && $item['tax_id'] !== null ? (string) $item['tax_id'] : null;
            /** @var Tax|null $tax */
            $tax = $taxId ? $taxes->get($taxId) : null;

            if (isset($item['product_id'])) {
                /** @var Product $product */
                $product = $products->get((string) $item['product_id']);
                $item['quantity'] = (string) $this->quantities->normalize($product, $item['quantity']);
            }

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
    private function productsForCompany(string $companyId, array $items): Collection
    {
        $productIds = collect($items)->pluck('product_id')->filter()
            ->map(static fn (mixed $id): string => (string) $id)->unique()->values();

        if ($productIds->isEmpty()) {
            return collect();
        }

        $products = Product::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->whereIn('id', $productIds)
            ->get()
            ->keyBy(static fn (Product $product): string => (string) $product->id);

        if ($products->count() !== $productIds->count()) {
            throw new BillingCalculationException('Uno de los productos no existe, esta inactivo o pertenece a otra empresa.');
        }

        return $products;
    }
}
