<?php

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('treats an item without a tax as tax free', function (): void {
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa sin impuesto',
        'ruc' => '1799999999002',
        'environment' => 'test',
        'active' => true,
    ]);

    $partner = Partner::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Consumidor de prueba',
        'identification_type' => 'ci',
        'identification' => '0912345678',
        'active' => true,
    ]);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'partner_id' => $partner->id,
        'type' => 'invoice',
        'number' => 'DRAFT-NO-TAX',
        'issue_date' => now()->toDateString(),
        'status' => 'draft',
        'currency' => 'USD',
    ]);

    DocumentItem::query()->create([
        'id' => (string) Str::uuid(),
        'document_id' => $document->id,
        'description' => 'Servicio no gravado',
        'quantity' => 2,
        'unit_price' => 15,
        'discount' => 0,
        'subtotal' => 30,
        'tax_id' => null,
    ]);

    $calculated = app(InvoiceService::class)->calculateTotals($document);

    expect((string) $calculated->subtotal)->toBe('30.00')
        ->and((string) $calculated->tax_total)->toBe('0.00')
        ->and((string) $calculated->total)->toBe('30.00');

    $xml = app(SriService::class)->generateXml($calculated);

    expect($xml)->toContain('<tarifa>0.00</tarifa>')
        ->and($xml)->toContain('<valor>0.00</valor>');
});
