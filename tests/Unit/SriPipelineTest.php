<?php

use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
use App\Domain\Billing\SriPipelineState;
use App\Jobs\ProcessSriInvoice;
use App\Models\Company;
use App\Models\Document;
use App\Models\SriProcess;
use App\Services\CompanyCertificateService;
use App\Services\CreditNoteSettlementService;
use App\Services\CreditNoteXmlValidator;
use App\Services\InvoiceDeliveryService;
use App\Services\InvoiceService;
use App\Services\InvoiceSnapshotService;
use App\Services\SriEndpointResolver;
use App\Services\SriService;
use App\Services\XmlSigner;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('usa la cola default salvo que exista una cola SRI dedicada', function (): void {
    config()->set('services.sri.queue', 'default');
    expect((new ProcessSriInvoice('company-1', 'document-1'))->queue)->toBe('default');

    config()->set('services.sri.queue', 'sri');
    expect((new ProcessSriInvoice('company-1', 'document-2'))->queue)->toBe('sri');
});

it('reanuda autorizacion pendiente sin repetir la recepcion', function (): void {
    [$document, $process] = sriPipelineDocument();
    $service = partialSriService();

    $service->shouldReceive('generateXml')->once()->andReturn('<factura/>');
    $service->shouldReceive('signXml')->once()->andReturn('<factura-firmada/>');
    $service->shouldReceive('send')->once()->andReturn(['estado' => 'RECIBIDA']);
    $service->shouldReceive('authorize')->twice()->andReturn(
        ['RespuestaAutorizacionComprobante' => ['autorizaciones' => []]],
        ['RespuestaAutorizacionComprobante' => ['autorizaciones' => ['autorizacion' => [
            'estado' => 'AUTORIZADO',
            'numeroAutorizacion' => 'AUT-001',
            'fechaAutorizacion' => now()->toISOString(),
        ]]]],
    );

    $service->process($document, $process);

    expect($process->fresh()->state)->toBe(SriPipelineState::Pending)
        ->and($process->fresh()->reception_accepted_at)->not->toBeNull()
        ->and($document->fresh()->sri_status)->toBe('pending');

    $service->process($document->fresh(), $process->fresh());

    expect($process->fresh()->state)->toBe(SriPipelineState::Authorized)
        ->and($process->fresh()->stage)->toBe('completed')
        ->and($document->fresh()->status)->toBe('authorized')
        ->and($document->fresh()->sri_status)->toBe('authorized');
});

it('persiste timeout para reintento y conserva la etapa fallida', function (): void {
    [$document, $process] = sriPipelineDocument();
    $service = partialSriService();

    $service->shouldReceive('generateXml')->once()->andReturn('<factura/>');
    $service->shouldReceive('signXml')->once()->andReturn('<factura-firmada/>');
    $service->shouldReceive('send')->once()->andThrow(new RuntimeException('Timeout de recepcion SRI.'));

    expect(fn () => $service->process($document, $process))->toThrow(RuntimeException::class);

    expect($process->fresh()->state)->toBe(SriPipelineState::Failed)
        ->and($process->fresh()->last_error)->toContain('Timeout')
        ->and($process->fresh()->next_attempt_at)->not->toBeNull()
        ->and($document->fresh()->sri_status)->toBe('error');
});

it('marca rechazo de recepcion como terminal', function (): void {
    [$document, $process] = sriPipelineDocument();
    $service = partialSriService();

    $service->shouldReceive('generateXml')->once()->andReturn('<factura/>');
    $service->shouldReceive('signXml')->once()->andReturn('<factura-firmada/>');
    $service->shouldReceive('send')->once()->andReturn([
        'RespuestaRecepcionComprobante' => [
            'estado' => 'DEVUELTA',
            'comprobantes' => [
                'comprobante' => [
                    'mensajes' => [
                        'mensaje' => [
                            'mensaje' => 'ARCHIVO NO CUMPLE ESTRUCTURA XML',
                            'informacionAdicional' => "Value '1.739130' excede fractionDigits 2.",
                        ],
                    ],
                ],
            ],
        ],
    ]);
    $service->shouldNotReceive('authorize');

    $service->process($document, $process);

    expect($process->fresh()->state)->toBe(SriPipelineState::Rejected)
        ->and($process->fresh()->last_error)->toContain('ARCHIVO NO CUMPLE ESTRUCTURA XML')
        ->and($process->fresh()->last_error)->toContain("Value '1.739130'")
        ->and($document->fresh()->status)->toBe('rejected')
        ->and($document->fresh()->sri_status)->toBe('rejected');
});

it('ignora un job duplicado cuando el outbox ya es terminal', function (): void {
    [$document, $process] = sriPipelineDocument([
        'status' => 'authorized',
        'sri_status' => 'authorized',
    ], SriPipelineState::Authorized);
    $service = Mockery::mock(SriService::class);
    $service->shouldNotReceive('process');

    (new ProcessSriInvoice((string) $document->company_id, (string) $document->id))
        ->handle($service, app(TenantContext::class));

    expect($process->fresh()->attempts)->toBe(0)
        ->and($process->fresh()->state)->toBe(SriPipelineState::Authorized);
});

it('consulta autorización cuando una recepción repetida informa clave ya registrada', function (): void {
    [$document, $process] = sriPipelineDocument();
    $service = partialSriService();
    $service->shouldReceive('generateXml')->once()->andReturn('<factura/>');
    $service->shouldReceive('signXml')->once()->andReturn('<factura-firmada/>');
    $service->shouldReceive('send')->once()->andReturn(['estado' => 'DEVUELTA', 'comprobantes' => [
        'comprobante' => ['mensajes' => ['mensaje' => ['identificador' => '43', 'mensaje' => 'CLAVE ACCESO REGISTRADA']]],
    ]]);
    $service->shouldReceive('authorize')->once()->andReturn(['autorizaciones' => ['autorizacion' => [
        'estado' => 'AUTORIZADO', 'numeroAutorizacion' => $document->access_key, 'fechaAutorizacion' => now()->toISOString(),
    ]]]);
    $service->process($document, $process);
    expect($document->fresh()->status)->toBe('authorized')
        ->and($process->fresh()->state)->toBe(SriPipelineState::Authorized);
});

function partialSriService(): SriService
{
    return Mockery::mock(SriService::class, [
        app(XmlSigner::class),
        app(CompanyCertificateService::class),
        app(InvoiceService::class),
        app(DocumentStateMachine::class),
        app(InvoiceSnapshotService::class),
        app(FinalConsumerInvoicePolicy::class),
        app(InvoiceDeliveryService::class),
        app(CreditNoteSettlementService::class),
        app(CreditNoteXmlValidator::class),
        app(SriEndpointResolver::class),
    ])->makePartial();
}

function sriPipelineDocument(array $overrides = [], SriPipelineState $state = SriPipelineState::Queued): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa Pipeline',
        'trade_name' => 'Pipeline',
        'ruc' => '1799999999001',
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito',
        'environment' => 'test',
        'active' => true,
    ]);

    $document = Document::query()->create(array_merge([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'invoice',
        'number' => 'DRAFT-SRI',
        'access_key' => '0123456789012345678901234567890123456789012345678',
        'issue_date' => now(),
        'currency' => 'USD',
        'status' => 'issued',
        'sri_status' => 'processing',
        'subtotal' => 10,
        'tax_total' => 0,
        'total' => 10,
    ], $overrides));

    $process = SriProcess::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'document_id' => $document->id,
        'state' => $state,
        'stage' => $state->value,
        'attempts' => 0,
    ]);

    return [$document, $process];
}
