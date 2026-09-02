<?php

use App\Jobs\SendAuthorizedInvoiceEmail;
use App\Models\Company;
use App\Models\Document;
use App\Models\Partner;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Services\InvoiceDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

it('encola una sola entrega automática y genera XML autorizado y RIDE', function (): void {
    Queue::fake();
    $company = Company::factory()->create(['name' => 'Emisor PDF', 'address' => 'Quito']);
    $partner = Partner::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'type' => 'customer', 'name' => 'Cliente Email',
        'identification_type' => 'ci', 'identification' => '1712345678',
        'email' => 'cliente@example.test', 'active' => true,
    ]);
    $accessKey = str_repeat('1', 49);
    $invoice = Document::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'partner_id' => $partner->id, 'type' => 'invoice',
        'number' => '001-001-000000777', 'access_key' => $accessKey, 'issue_date' => today(),
        'status' => 'authorized', 'sri_status' => 'authorized', 'subtotal' => 20,
        'tax_total' => 3, 'total' => 23, 'currency' => 'USD', 'sri_authorization_date' => now(),
        'sri_response' => ['RespuestaAutorizacionComprobante' => ['autorizaciones' => ['autorizacion' => [
            'estado' => 'AUTORIZADO', 'numeroAutorizacion' => $accessKey,
            'fechaAutorizacion' => now()->toIso8601String(), 'ambiente' => 'PRUEBAS',
            'comprobante' => '<factura id="comprobante" version="1.1.0"><infoTributaria/></factura>',
        ]]]],
    ]);

    $service = app(InvoiceDeliveryService::class);
    $service->queueAutomatic($invoice);
    $service->queueAutomatic($invoice);

    Queue::assertPushed(SendAuthorizedInvoiceEmail::class, 1);
    expect($invoice->emailDeliveries()->count())->toBe(1);

    $artifacts = app(AuthorizedInvoiceArtifacts::class);
    expect($artifacts->authorizedXml($invoice->fresh(['company'])))->toContain('<estado>AUTORIZADO</estado>')
        ->and($artifacts->authorizedXml($invoice->fresh(['company'])))->toContain('<![CDATA[<factura')
        ->and($artifacts->ridePdf($invoice->fresh()))->toStartWith('%PDF-');
});
