<?php

declare(strict_types=1);

namespace App\Domain\Billing\Calculation;

final readonly class InvoiceLineResult
{
    public function __construct(
        public int $index,
        public ?string $productId,
        public ?string $taxId,
        public string $description,
        public bool $taxIncluded,
        public string $quantity,
        public string $sourceUnitPrice,
        public string $sourceDiscount,
        public string $unitPrice,
        public string $discount,
        public string $grossSubtotal,
        public string $subtotal,
        public string $taxRate,
        public string $taxAmount,
        public string $total,
        public ?string $taxName = null,
        public ?string $taxSriCode = null,
    ) {}

    /** @return array<string, int|string|bool|null> */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'product_id' => $this->productId,
            'tax_id' => $this->taxId,
            'description' => $this->description,
            'tax_included' => $this->taxIncluded,
            'quantity' => $this->quantity,
            'source_unit_price' => $this->sourceUnitPrice,
            'source_discount' => $this->sourceDiscount,
            'unit_price' => $this->unitPrice,
            'discount' => $this->discount,
            'gross_subtotal' => $this->grossSubtotal,
            'subtotal' => $this->subtotal,
            'tax_rate' => $this->taxRate,
            'tax_amount' => $this->taxAmount,
            'total' => $this->total,
            'tax_name' => $this->taxName,
            'tax_sri_code' => $this->taxSriCode,
        ];
    }
}
