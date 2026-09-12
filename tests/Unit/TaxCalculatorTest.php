<?php

use App\Domain\Tax\TaxCalculator;
use Brick\Math\BigDecimal;

it('calcula impuesto excluido y separa impuesto incluido con el mismo redondeo', function (): void {
    $calculator = app(TaxCalculator::class);
    $rate = $calculator->rate('15');

    expect((string) $calculator->exclusiveAmount(BigDecimal::of('20.00'), $rate))->toBe('3.00');

    $included = $calculator->splitIncluded(BigDecimal::of('23.00'), $rate);
    expect((string) $included['base'])->toBe('20.00')
        ->and((string) $included['tax'])->toBe('3.00');
});

it('rechaza tasas fuera del dominio tributario', function (string $rate): void {
    app(TaxCalculator::class)->rate($rate);
})->with(['-0.01', '100.01'])->throws(InvalidArgumentException::class);
