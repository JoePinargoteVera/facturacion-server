<?php

use App\Domain\Billing\Calculation\BillingCalculationException;
use App\Domain\Billing\Calculation\InvoiceCalculator;

it('calcula lineas mixtas con redondeo comercial determinista', function (): void {
    $result = app(InvoiceCalculator::class)->calculate([
        [
            'description' => 'IVA excluido',
            'quantity' => '2',
            'unit_price' => '10',
            'discount' => '1',
            'tax_rate' => '12',
            'tax_id' => 'tax-12',
        ],
        [
            'description' => 'IVA incluido',
            'quantity' => '2',
            'unit_price' => '11.50',
            'discount' => '0',
            'tax_rate' => '15',
            'tax_id' => 'tax-15',
            'tax_included' => true,
        ],
        [
            'description' => 'Centavos tarifa cero',
            'quantity' => '3.333',
            'unit_price' => '0.10',
            'discount' => '0.01',
            'tax_rate' => '0',
        ],
    ]);

    expect($result->grossSubtotal)->toBe('40.33')
        ->and($result->discountTotal)->toBe('1.01')
        ->and($result->subtotal)->toBe('39.32')
        ->and($result->taxTotal)->toBe('5.28')
        ->and($result->total)->toBe('44.60')
        ->and($result->lines[0]->subtotal)->toBe('19.00')
        ->and($result->lines[0]->taxAmount)->toBe('2.28')
        ->and($result->lines[1]->unitPrice)->toBe('10.000000')
        ->and($result->lines[1]->subtotal)->toBe('20.00')
        ->and($result->lines[1]->taxAmount)->toBe('3.00')
        ->and($result->lines[1]->total)->toBe('23.00')
        ->and($result->lines[2]->subtotal)->toBe('0.32')
        ->and($result->lines[2]->taxAmount)->toBe('0.00');
});

it('rechaza descuentos superiores al bruto de la linea', function (): void {
    app(InvoiceCalculator::class)->calculate([
        [
            'description' => 'Descuento invalido',
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '10.01',
            'tax_rate' => '12',
        ],
    ]);
})->throws(BillingCalculationException::class, 'no puede superar');

it('normaliza precio y descuento incluidos en impuesto sin perder el total capturado', function (): void {
    $result = app(InvoiceCalculator::class)->calculate([[
        'description' => 'Precio y descuento con IVA',
        'quantity' => '1',
        'unit_price' => '11.50',
        'discount' => '1.15',
        'tax_rate' => '15',
        'tax_included' => true,
    ]]);

    expect($result->grossSubtotal)->toBe('10.00')
        ->and($result->discountTotal)->toBe('1.00')
        ->and($result->subtotal)->toBe('9.00')
        ->and($result->taxTotal)->toBe('1.35')
        ->and($result->total)->toBe('10.35')
        ->and($result->lines[0]->sourceDiscount)->toBe('1.15')
        ->and($result->lines[0]->discount)->toBe('1.00');
});
