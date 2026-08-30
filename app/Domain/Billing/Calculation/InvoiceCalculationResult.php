<?php

declare(strict_types=1);

namespace App\Domain\Billing\Calculation;

final readonly class InvoiceCalculationResult
{
    /**
     * @param  list<InvoiceLineResult>  $lines
     * @param  list<array<string, string|null>>  $taxes
     */
    public function __construct(
        public array $lines,
        public string $grossSubtotal,
        public string $discountTotal,
        public string $subtotal,
        public string $taxTotal,
        public string $total,
        public array $taxes,
        public string $currency = 'USD',
        public string $rounding = 'HALF_UP_PER_LINE',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'rounding' => $this->rounding,
            'gross_subtotal' => $this->grossSubtotal,
            'discount_total' => $this->discountTotal,
            'subtotal' => $this->subtotal,
            'tax_total' => $this->taxTotal,
            'total' => $this->total,
            'taxes' => $this->taxes,
            'lines' => array_map(
                static fn (InvoiceLineResult $line): array => $line->toArray(),
                $this->lines,
            ),
        ];
    }
}
