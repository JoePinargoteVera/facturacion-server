<?php

use App\Actions\IssueInvoiceAction;
use App\Jobs\ProcessSriInvoice;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\IdempotencyKey;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Tax;
use App\Models\User;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('services.xml_signer.token', 'signer-test-token');
    Queue::fake();
});

it('crea una factura en borrador con el esquema actual', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this
        ->withHeaders($headers)
        ->postJson('/api/invoices', [
            'company_id' => $context['company']->id,
            'partner_id' => $context['partner']->id,
            'currency' => 'USD',
            'issue_now' => false,
            'items' => [
                [
                    'product_id' => $context['product']->id,
                    'tax_id' => $context['tax']->id,
                    'description' => 'Servicio de implementacion',
                    'quantity' => 2,
                    'unit_price' => 15.50,
                    'discount' => 1.00,
                ],
            ],
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.company_id', $context['company']->id)
        ->assertJsonPath('data.partner_id', $context['partner']->id)
        ->assertJsonPath('data.type', 'invoice')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.currency', 'USD')
        ->assertJsonPath('data.items.0.product_id', $context['product']->id)
        ->assertJsonPath('data.items.0.tax.id', $context['tax']->id);

    $this->assertDatabaseHas('documents', [
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => 'invoice',
        'status' => 'draft',
    ]);

    $this->assertDatabaseCount('document_items', 1);
});

it('abre el RIDE con una URL temporal y conserva el nombre nativo de descarga', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => 'invoice',
        'number' => '001-001-000000015',
        'issue_date' => now()->toDateString(),
        'status' => 'authorized',
        'sri_status' => 'authorized',
        'subtotal' => 100,
        'tax_total' => 15,
        'total' => 115,
        'currency' => 'USD',
    ]);

    $this->mock(AuthorizedInvoiceArtifacts::class, function ($mock): void {
        $mock->shouldReceive('ridePdf')->once()->andReturn('%PDF-test');
    });

    $urlResponse = $this->withHeaders($headers)
        ->getJson("/api/invoices/{$document->id}/ride-url")
        ->assertOk()
        ->assertJsonStructure(['data' => ['url', 'expires_at']]);

    $signedUrl = $urlResponse->json('data.url');
    expect($signedUrl)->toBeString()
        ->and(parse_url($signedUrl, PHP_URL_HOST))->toBeNull();

    $this->get($signedUrl)
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'inline; filename="RIDE-001-001-000000015.pdf"')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertContent('%PDF-test');

    $this->get($signedUrl.'&tampered=1')->assertForbidden();
});

it('firma el xml y envia el p12 y claves cifrados al microservicio', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => 'invoice',
        'number' => '000000123',
        'access_key' => str_repeat('1', 49),
        'establishment' => '001',
        'emission_point' => '001',
        'issue_date' => now()->toDateString(),
        'status' => 'issued',
        'sri_status' => 'processing',
        'subtotal' => 20.00,
        'tax_total' => 2.40,
        'total' => 22.40,
        'currency' => 'USD',
    ]);

    DocumentItem::query()->create([
        'id' => (string) Str::uuid(),
        'document_id' => $document->id,
        'product_id' => $context['product']->id,
        'tax_id' => $context['tax']->id,
        'description' => 'Servicio mensual',
        'quantity' => 1.00,
        'unit_price' => 20.00,
        'discount' => 0.00,
        'subtotal' => 20.00,
    ]);

    $certificateBinary = 'dummy-p12-binary-content';
    $certificatePassword = 'P12-Super-Secreta';
    $keyPassword = 'Key-Secreta';

    DigitalCertificate::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'file' => $certificateBinary,
        'password_encrypted' => Crypt::encryptString($certificatePassword),
        'key_password_encrypted' => Crypt::encryptString($keyPassword),
        'alias' => 'facturacion',
        'keystore_type' => 'pkcs12',
        'full_chain' => true,
        'is_active' => true,
        'active' => true,
        'expires_at' => now()->addYear()->toDateString(),
    ]);

    $cryptoSecret = '0123456789abcdef0123456789abcdef';

    config()->set('services.xml_signer.url', 'http://signer.test');
    config()->set('services.xml_signer.token', 'signer-test-token');
    config()->set('services.xml_signer.request_crypto_enabled', true);
    config()->set('services.xml_signer.request_crypto_secret_base64', base64_encode($cryptoSecret));

    $signedXml = '<?xml version="1.0" encoding="UTF-8"?><factura id="comprobante"><Signature>ok</Signature></factura>';

    Http::fake([
        'http://signer.test/api/sign' => Http::response([
            'signedXml' => $signedXml,
        ], 200),
    ]);

    $response = $this
        ->withHeaders($headers)
        ->get("/api/invoices/{$document->id}/xml?signed=1");

    $response->assertOk();
    expect((string) $response->headers->get('content-type'))->toContain('application/xml');
    expect($response->getContent())->toBe($signedXml);

    $expectedKeystoreBase64 = base64_encode($certificateBinary);

    Http::assertSent(function (Request $request) use ($expectedKeystoreBase64, $certificatePassword, $keyPassword, $cryptoSecret) {
        if ($request->url() !== 'http://signer.test/api/sign') {
            return false;
        }

        $payload = $request->data();
        $material = $payload['signerMaterial'] ?? null;

        expect($request->hasHeader('Authorization', 'Bearer signer-test-token'))->toBeTrue();
        expect($payload['xml'] ?? null)->toBeString()->toContain('<factura');
        expect($material)->toBeArray();
        expect($material)->toHaveKeys([
            'keystoreBase64Encrypted',
            'keystoreIvBase64',
            'keystorePasswordEncrypted',
            'keystorePasswordIvBase64',
            'keyPasswordEncrypted',
            'keyPasswordIvBase64',
        ]);
        expect($material)->not->toHaveKey('keystoreBase64');
        expect($material)->not->toHaveKey('keystorePassword');
        expect($material)->not->toHaveKey('keyPassword');

        $decryptedKeystoreBase64 = decryptSignerField(
            $material['keystoreBase64Encrypted'],
            $material['keystoreIvBase64'],
            $cryptoSecret
        );
        $decryptedKeystorePassword = decryptSignerField(
            $material['keystorePasswordEncrypted'],
            $material['keystorePasswordIvBase64'],
            $cryptoSecret
        );
        $decryptedKeyPassword = decryptSignerField(
            $material['keyPasswordEncrypted'],
            $material['keyPasswordIvBase64'],
            $cryptoSecret
        );

        expect($decryptedKeystoreBase64)->toBe($expectedKeystoreBase64);
        expect($decryptedKeystorePassword)->toBe($certificatePassword);
        expect($decryptedKeyPassword)->toBe($keyPassword);

        return true;
    });

    Http::assertSentCount(1);
});

it('usa el p12 configurado por archivo cuando no hay certificado en base', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => 'invoice',
        'number' => '000000124',
        'access_key' => str_repeat('2', 49),
        'establishment' => '001',
        'emission_point' => '001',
        'issue_date' => now()->toDateString(),
        'status' => 'issued',
        'sri_status' => 'processing',
        'subtotal' => 20.00,
        'tax_total' => 2.40,
        'total' => 22.40,
        'currency' => 'USD',
    ]);

    DocumentItem::query()->create([
        'id' => (string) Str::uuid(),
        'document_id' => $document->id,
        'product_id' => $context['product']->id,
        'tax_id' => $context['tax']->id,
        'description' => 'Servicio mensual',
        'quantity' => 1.00,
        'unit_price' => 20.00,
        'discount' => 0.00,
        'subtotal' => 20.00,
    ]);

    $certificateBinary = 'local-p12-binary-content';
    $certificatePassword = 'P12-Local-Secreta';
    $keyPassword = 'Key-Local-Secreta';
    $certificatePath = storage_path('framework/testing/local-firma.p12');

    if (! is_dir(dirname($certificatePath))) {
        mkdir(dirname($certificatePath), 0777, true);
    }

    file_put_contents($certificatePath, $certificateBinary);

    config()->set('services.xml_signer.url', 'http://signer.test');
    config()->set('services.xml_signer.keystore_path', $certificatePath);
    config()->set('services.xml_signer.keystore_password', $certificatePassword);
    config()->set('services.xml_signer.key_password', $keyPassword);
    config()->set('services.xml_signer.keystore_alias', 'archivo-local');
    config()->set('services.xml_signer.keystore_type', 'pkcs12');
    config()->set('services.xml_signer.full_chain', false);
    config()->set('services.xml_signer.request_crypto_enabled', true);
    config()->set('services.xml_signer.request_crypto_secret_base64', base64_encode('0123456789abcdef0123456789abcdef'));

    $signedXml = '<?xml version="1.0" encoding="UTF-8"?><factura id="comprobante"><Signature>ok</Signature></factura>';

    Http::fake([
        'http://signer.test/api/sign' => Http::response([
            'signedXml' => $signedXml,
        ], 200),
    ]);

    $response = $this
        ->withHeaders($headers)
        ->get("/api/invoices/{$document->id}/xml?signed=1");

    $response->assertOk();
    expect($response->getContent())->toBe($signedXml);

    Http::assertSent(function (Request $request) {
        $payload = $request->data();
        $material = $payload['signerMaterial'] ?? null;

        expect($request->url())->toBe('http://signer.test/api/sign');
        expect($request->hasHeader('Authorization', 'Bearer signer-test-token'))->toBeTrue();
        expect($material)->toBeArray();
        expect($material['alias'] ?? null)->toBe('archivo-local');
        expect($material['keystoreType'] ?? null)->toBe('pkcs12');
        expect($material['fullChain'] ?? null)->toBeFalse();
        expect($material)->toHaveKeys([
            'keystoreBase64Encrypted',
            'keystoreIvBase64',
            'keystorePasswordEncrypted',
            'keystorePasswordIvBase64',
        ]);
        expect($material)->not->toHaveKeys(['keystoreBase64', 'keystorePassword', 'keyPassword']);

        return true;
    });

    Http::assertSentCount(1);

    if (is_file($certificatePath)) {
        unlink($certificatePath);
    }
});

it('crea secuencia automatica al emitir una factura sin configuracion previa', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    expect(Sequence::query()->count())->toBe(0);

    $response = $this
        ->withHeaders($headers)
        ->postJson('/api/invoices', [
            'company_id' => $context['company']->id,
            'partner_id' => $context['partner']->id,
            'currency' => 'USD',
            'issue_now' => true,
            'items' => [
                [
                    'product_id' => $context['product']->id,
                    'tax_id' => $context['tax']->id,
                    'description' => 'Servicio mensual',
                    'quantity' => 1,
                    'unit_price' => 20.00,
                    'discount' => 0,
                ],
            ],
        ]);

    $response->assertAccepted();

    $sequence = Sequence::query()
        ->where('company_id', $context['company']->id)
        ->where('document_type', 'invoice')
        ->first();

    expect($sequence)->not->toBeNull();
    expect($sequence?->establishment)->toBe('001');
    expect($sequence?->emission_point)->toBe('001');
    expect((int) $sequence?->current_number)->toBe(1);
});

it('mantiene la secuencia reservada cuando la factura se autoriza', function () {
    $context = buildInvoiceContext();
    $invoiceService = app(InvoiceService::class);

    $numberData = $invoiceService->reserveInvoiceNumberData($context['company']->id);

    expect($numberData['sequential'])->toBe('000000001');
    expect(Sequence::query()->count())->toBe(1);
    expect((int) Sequence::query()->first()->current_number)->toBe(1);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => 'invoice',
        'number' => $numberData['sequential'],
        'access_key' => str_repeat('1', 49),
        'establishment' => '001',
        'emission_point' => '001',
        'issue_date' => now()->toDateString(),
        'status' => 'authorized',
        'sri_status' => 'authorized',
        'subtotal' => 20.00,
        'tax_total' => 2.40,
        'total' => 22.40,
        'currency' => 'USD',
    ]);

    $invoiceService->syncAuthorizedInvoiceSequence($document);

    $sequence = Sequence::query()->first();
    expect((int) $sequence->current_number)->toBe(1);
});

it('no permite crear factura con cliente inactivo', function () {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $context['partner']->forceFill(['active' => false])->save();

    $response = $this
        ->withHeaders($headers)
        ->postJson('/api/invoices', [
            'company_id' => $context['company']->id,
            'partner_id' => $context['partner']->id,
            'currency' => 'USD',
            'issue_now' => false,
            'items' => [
                [
                    'product_id' => $context['product']->id,
                    'tax_id' => $context['tax']->id,
                    'description' => 'Servicio mensual',
                    'quantity' => 1,
                    'unit_price' => 20.00,
                    'discount' => 0,
                ],
            ],
        ]);

    $response
        ->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', 'Error de validacion');

    expect(data_get($response->json(), 'error.partner_id'))->toBeArray();
});

it('usa la compania del usuario autenticado aunque se envie otro company_id', function () {
    $context = buildInvoiceContext();
    $otherContext = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this
        ->withHeaders($headers)
        ->postJson('/api/invoices', [
            'company_id' => $otherContext['company']->id,
            'partner_id' => $context['partner']->id,
            'currency' => 'USD',
            'issue_now' => false,
            'items' => [
                [
                    'product_id' => $context['product']->id,
                    'tax_id' => $context['tax']->id,
                    'description' => 'Servicio mensual',
                    'quantity' => 1,
                    'unit_price' => 20.00,
                    'discount' => 0,
                ],
            ],
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.company_id', $context['company']->id);
});

it('no permite ver facturas de otra compania', function () {
    $ownerContext = buildInvoiceContext();
    $otherContext = buildInvoiceContext();

    $headers = authHeadersForCompany($ownerContext['company']->id);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $otherContext['company']->id,
        'partner_id' => $otherContext['partner']->id,
        'type' => 'invoice',
        'number' => '000000123',
        'access_key' => str_repeat('1', 49),
        'establishment' => '001',
        'emission_point' => '001',
        'issue_date' => now()->toDateString(),
        'status' => 'issued',
        'sri_status' => 'processing',
        'subtotal' => 20.00,
        'tax_total' => 2.40,
        'total' => 22.40,
        'currency' => 'USD',
    ]);

    $this
        ->withHeaders($headers)
        ->getJson("/api/invoices/{$document->id}")
        ->assertNotFound();
});

it('expone un preview decimal autoritativo para impuestos incluidos y excluidos', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $tax15 = Tax::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'name' => 'IVA 15%',
        'percentage' => 15,
        'sri_code' => '4',
        'active' => true,
    ]);

    $response = $this->withHeaders($headers)->postJson('/api/invoices/preview', [
        'company_id' => (string) Str::uuid(),
        'currency' => 'USD',
        'items' => [
            [
                'product_id' => $context['product']->id,
                'tax_id' => $context['tax']->id,
                'description' => 'IVA excluido',
                'quantity' => '2',
                'unit_price' => '10',
                'discount' => '1',
                'tax_included' => false,
            ],
            [
                'product_id' => $context['product']->id,
                'tax_id' => $tax15->id,
                'description' => 'IVA incluido',
                'quantity' => '2',
                'unit_price' => '11.50',
                'discount' => '0',
                'tax_included' => true,
            ],
            [
                'product_id' => $context['product']->id,
                'tax_id' => null,
                'description' => 'Tarifa cero',
                'quantity' => '3.333',
                'unit_price' => '0.10',
                'discount' => '0.01',
                'tax_included' => false,
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.rounding', 'HALF_UP_PER_LINE')
        ->assertJsonPath('data.gross_subtotal', '40.33')
        ->assertJsonPath('data.discount_total', '1.01')
        ->assertJsonPath('data.subtotal', '39.32')
        ->assertJsonPath('data.tax_total', '5.28')
        ->assertJsonPath('data.total', '44.60')
        ->assertJsonPath('data.lines.1.unit_price', '10.000000')
        ->assertJsonPath('data.lines.1.tax_amount', '3.00');
});

it('impide usar impuestos de otra empresa en el preview', function (): void {
    $context = buildInvoiceContext();
    $otherContext = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this->withHeaders($headers)->postJson('/api/invoices/preview', [
        'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $otherContext['tax']->id,
            'description' => 'Impuesto ajeno',
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '0',
        ]],
    ]);

    $response->assertUnprocessable()->assertJsonFragment([
        'items.0.tax_id' => ['El impuesto debe estar activo y pertenecer a la empresa del usuario.'],
    ]);
});

it('persiste exactamente los snapshots obtenidos por el motor decimal', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this->withHeaders($headers)->postJson('/api/invoices', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Precio con IVA',
            'quantity' => '2',
            'unit_price' => '11.20',
            'discount' => '0',
            'tax_included' => true,
        ]],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.subtotal', 20)
        ->assertJsonPath('data.tax_total', 2.4)
        ->assertJsonPath('data.total', 22.4)
        ->assertJsonPath('data.items.0.tax_included', true)
        ->assertJsonPath('data.items.0.tax_rate', 12)
        ->assertJsonPath('data.items.0.tax_amount', 2.4);

    $this->assertDatabaseHas('document_items', [
        'source_unit_price' => 11.2,
        'unit_price' => 10,
        'subtotal' => 20,
        'tax_rate' => 12,
        'tax_amount' => 2.4,
        'total' => 22.4,
    ]);

    $document = Document::query()->findOrFail($response->json('data.id'));
    $xml = app(SriService::class)->generateXml($document);

    expect($xml)->toContain('<factura id="comprobante" version="1.1.0">')
        ->and($xml)->toContain('<cantidad>2.000000</cantidad>')
        ->and($xml)->toContain('<precioUnitario>10.000000</precioUnitario>')
        ->and($xml)->toContain('<totalSinImpuestos>20.00</totalSinImpuestos>')
        ->and($xml)->toContain('<valor>2.40</valor>')
        ->and($xml)->toContain('<importeTotal>22.40</importeTotal>');
});

it('declara factura 1.1.0 cuando el precio sin IVA requiere seis decimales', function (): void {
    $context = buildInvoiceContext();
    $context['tax']->forceFill(['percentage' => 15, 'sri_code' => '4'])->save();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this->withHeaders($headers)->postJson('/api/invoices', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Precio comercial con IVA incluido',
            'quantity' => '3',
            'unit_price' => '2.00',
            'discount' => '0',
            'tax_included' => true,
        ]],
    ])->assertCreated();

    $document = Document::query()->findOrFail($response->json('data.id'));
    $xml = app(SriService::class)->generateXml($document);

    expect($xml)->toContain('<factura id="comprobante" version="1.1.0">')
        ->and($xml)->toContain('<precioUnitario>1.739130</precioUnitario>')
        ->and($xml)->toContain('<precioTotalSinImpuesto>5.22</precioTotalSinImpuesto>')
        ->and($xml)->toContain('<valor>0.78</valor>')
        ->and($xml)->toContain('<importeTotal>6.00</importeTotal>');
});

it('rechaza totales manipulados y descuentos superiores al importe bruto', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $manipulatedResponse = $this->withHeaders($headers)->postJson('/api/invoices/preview', [
        'currency' => 'USD',
        'total' => '0.01',
        'items' => [[
            'product_id' => $context['product']->id,
            'description' => 'Manipulada',
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '10.01',
        ]],
    ]);

    $manipulatedResponse->assertUnprocessable()
        ->assertJsonPath('error.total.0', 'El campo total está prohibido.');

    $this->withHeaders($headers)->postJson('/api/invoices/preview', [
        'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id,
            'description' => 'Descuento invalido',
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '10.01',
        ]],
    ])->assertUnprocessable()->assertJsonPath('message', 'El descuento de la linea 1 no puede superar su importe bruto.');
});

it('permite editar solo borradores y recalcula sus snapshots monetarios', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $created = $this->withHeaders($headers)->postJson('/api/invoices', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Version inicial',
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '0',
        ]],
    ])->assertCreated();

    $documentId = (string) $created->json('data.id');

    $this->withHeaders($headers)->putJson("/api/invoices/{$documentId}", [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Version recalculada',
            'quantity' => '2',
            'unit_price' => '10',
            'discount' => '1',
        ]],
    ])->assertOk()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.subtotal', 19)
        ->assertJsonPath('data.tax_total', 2.28)
        ->assertJsonPath('data.total', 21.28)
        ->assertJsonPath('data.items.0.description', 'Version recalculada');

    $this->assertDatabaseCount('document_items', 1);
    $this->assertDatabaseHas('audit_logs', [
        'action' => 'updated',
        'table_name' => 'documents',
        'record_id' => $documentId,
    ]);
});

it('sella la factura emitida y genera el xml desde el snapshot inmutable', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $created = $this->withHeaders($headers)->postJson('/api/invoices', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Concepto original',
            'quantity' => '1',
            'unit_price' => '20',
            'discount' => '0',
        ]],
    ])->assertCreated();

    $document = Document::query()->findOrFail($created->json('data.id'));
    $action = app(IssueInvoiceAction::class);
    $action->execute($document);

    $issued = $document->fresh();
    expect($issued?->issued_snapshot)->toBeArray()
        ->and($issued?->issued_at)->not->toBeNull();

    $context['company']->forceFill(['name' => 'Compania alterada'])->save();
    $context['partner']->forceFill(['name' => 'Cliente alterado'])->save();
    $context['product']->forceFill(['sku' => 'SKU-ALTERADO'])->save();
    $context['tax']->forceFill(['percentage' => 15])->save();

    $xml = $this->withHeaders($headers)->get("/api/invoices/{$document->id}/xml")
        ->assertOk()
        ->getContent();

    expect($xml)->toContain('<razonSocial>Compania Demo</razonSocial>')
        ->and($xml)->toContain('<razonSocialComprador>Cliente Demo</razonSocialComprador>')
        ->and($xml)->toContain('<codigoPrincipal>SERV-001</codigoPrincipal>')
        ->and($xml)->toContain('<tarifa>12.00</tarifa>')
        ->and($xml)->not->toContain('alterado');

    $this->withHeaders($headers)->putJson("/api/invoices/{$document->id}", [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id,
            'description' => 'Intento de mutacion',
            'quantity' => '1',
            'unit_price' => '1',
        ]],
    ])->assertConflict()->assertJsonPath('message', 'Solo se puede modificar una factura en estado borrador.');

    expect($document->fresh()->items()->first()?->description)->toBe('Concepto original');
});

it('anula un borrador con motivo y bloquea nuevas transiciones', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $created = $this->withHeaders($headers)->postJson('/api/invoices', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'items' => [[
            'product_id' => $context['product']->id,
            'description' => 'Borrador anulable',
            'quantity' => '1',
            'unit_price' => '10',
        ]],
    ])->assertCreated();

    $documentId = (string) $created->json('data.id');

    $this->withHeaders($headers)->postJson("/api/invoices/{$documentId}/cancel", [
        'reason' => 'Solicitud expresa del cliente.',
    ])->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.cancellation_reason', 'Solicitud expresa del cliente.');

    $cancelled = Document::query()->findOrFail($documentId);
    expect($cancelled->cancelled_at)->not->toBeNull()
        ->and($cancelled->cancelled_by)->not->toBeNull();

    $audit = AuditLog::query()
        ->where('table_name', 'documents')
        ->where('record_id', $documentId)
        ->where('action', 'updated')
        ->latest()
        ->firstOrFail();

    expect(data_get($audit->old_data, 'status'))->toBe('draft')
        ->and(data_get($audit->new_data, 'status'))->toBe('cancelled')
        ->and($audit->user_id)->not->toBeNull();

    $this->withHeaders($headers)->postJson("/api/invoices/{$documentId}/cancel", [
        'reason' => 'Segundo intento invalido.',
    ])->assertConflict();

    $this->withHeaders($headers)->postJson("/api/invoices/{$documentId}/issue")
        ->assertConflict();
});

it('exige una clave idempotente valida para crear facturas', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    unset($headers['Idempotency-Key']);

    $this->withHeaders($headers)
        ->postJson('/api/invoices', invoiceRequestPayload($context))
        ->assertBadRequest()
        ->assertJsonPath('success', false);

    expect(Document::query()->where('company_id', $context['company']->id)->count())->toBe(0);
});

it('reproduce la primera respuesta para la misma clave y payload', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = 'invoice-replay-key-001';
    $payload = invoiceRequestPayload($context);

    $first = $this->withHeaders($headers)->postJson('/api/invoices', $payload)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'false');

    $reorderedPayload = [
        'items' => $payload['items'],
        'issue_now' => false,
        'currency' => 'USD',
        'payment_method_id' => $context['paymentMethod']->id,
        'partner_id' => $context['partner']->id,
    ];

    $replayed = $this->withHeaders($headers)->postJson('/api/invoices', $reorderedPayload)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true');

    expect($replayed->json('data.id'))->toBe($first->json('data.id'))
        ->and(Document::query()->where('company_id', $context['company']->id)->count())->toBe(1);

    $this->assertDatabaseHas('idempotency_keys', [
        'company_id' => $context['company']->id,
        'operation' => 'invoices.store',
        'key' => 'invoice-replay-key-001',
        'state' => 'completed',
        'response_status' => 201,
    ]);
});

it('rechaza reutilizar una clave con un payload diferente', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = 'invoice-conflict-key-001';

    $this->withHeaders($headers)
        ->postJson('/api/invoices', invoiceRequestPayload($context, 'Concepto inicial'))
        ->assertCreated();

    $this->withHeaders($headers)
        ->postJson('/api/invoices', invoiceRequestPayload($context, 'Concepto alterado'))
        ->assertConflict()
        ->assertJsonPath('message', 'La clave idempotente ya fue utilizada con un payload diferente.');

    expect(Document::query()->where('company_id', $context['company']->id)->count())->toBe(1);
});

it('rechaza temporalmente una solicitud idempotente que sigue en proceso', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = 'invoice-processing-key-001';
    $payload = invoiceRequestPayload($context);

    $this->withHeaders($headers)->postJson('/api/invoices', $payload)->assertCreated();

    IdempotencyKey::query()
        ->where('company_id', $context['company']->id)
        ->where('key', 'invoice-processing-key-001')
        ->update(['state' => 'processing']);

    $this->withHeaders($headers)
        ->postJson('/api/invoices', $payload)
        ->assertConflict()
        ->assertHeader('Retry-After', '1');

    expect(Document::query()->where('company_id', $context['company']->id)->count())->toBe(1);
});

it('permite operaciones distintas con claves distintas y aísla la clave por empresa', function (): void {
    $firstContext = buildInvoiceContext();
    $secondContext = buildInvoiceContext();
    $sharedKey = 'tenant-shared-key-001';
    $firstHeaders = authHeadersForCompany($firstContext['company']->id);
    $secondHeaders = authHeadersForCompany($secondContext['company']->id);
    $firstHeaders['Idempotency-Key'] = $sharedKey;
    $secondHeaders['Idempotency-Key'] = $sharedKey;

    $this->withHeaders($firstHeaders)
        ->postJson('/api/invoices', invoiceRequestPayload($firstContext))
        ->assertCreated();
    JWTAuth::unsetToken();
    app('auth')->forgetGuards();
    $this->withHeaders($secondHeaders)
        ->postJson('/api/invoices', invoiceRequestPayload($secondContext))
        ->assertCreated();

    JWTAuth::unsetToken();
    app('auth')->forgetGuards();
    $firstHeaders['Idempotency-Key'] = 'tenant-new-key-002';
    $this->withHeaders($firstHeaders)
        ->postJson('/api/invoices', invoiceRequestPayload($firstContext, 'Segunda factura'))
        ->assertCreated();

    expect(Document::query()->where('company_id', $firstContext['company']->id)->count())->toBe(2)
        ->and(Document::query()->where('company_id', $secondContext['company']->id)->count())->toBe(1);
});

it('reproduce la emision sin repetir SRI ni reserva de secuencia', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = 'create-before-issue-001';

    $created = $this->withHeaders($headers)
        ->postJson('/api/invoices', invoiceRequestPayload($context))
        ->assertCreated();

    $headers['Idempotency-Key'] = 'issue-replay-key-001';
    $path = '/api/invoices/'.$created->json('data.id').'/issue';

    $first = $this->withHeaders($headers)->postJson($path)
        ->assertAccepted()
        ->assertHeader('Idempotency-Replayed', 'false');
    $replayed = $this->withHeaders($headers)->postJson($path)
        ->assertAccepted()
        ->assertHeader('Idempotency-Replayed', 'true');

    expect($replayed->json('data.id'))->toBe($first->json('data.id'))
        ->and((int) Sequence::query()->firstOrFail()->current_number)->toBe(1);

    $this->withHeaders($headers)->getJson('/api/invoices/'.$created->json('data.id').'/sri-status')
        ->assertOk()
        ->assertJsonPath('data.sri_process.state', 'queued')
        ->assertJsonPath('data.sri_process.stage', 'queued');

    $headers['Idempotency-Key'] = 'issue-retry-while-queued-001';
    $this->withHeaders($headers)->postJson('/api/invoices/'.$created->json('data.id').'/sri-retry')
        ->assertAccepted();

    Queue::assertPushed(ProcessSriInvoice::class, 1);
});

it('reserva secuenciales consecutivos y rechaza dos secuencias activas', function (): void {
    $context = buildInvoiceContext();
    $service = app(InvoiceService::class);

    $first = $service->reserveInvoiceNumberData($context['company']->id);
    $second = $service->reserveInvoiceNumberData($context['company']->id);

    expect($first['sequential'])->toBe('000000001')
        ->and($second['sequential'])->toBe('000000002')
        ->and((int) Sequence::query()->firstOrFail()->current_number)->toBe(2);

    expect(fn () => Sequence::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'document_type' => 'invoice',
        'establishment' => '002',
        'emission_point' => '001',
        'active' => true,
        'current_number' => 0,
    ]))->toThrow(QueryException::class);
});

it('cubre el flujo de consumidor final hasta el XML y bloquea su anulacion tras emitir', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);

    $response = $this->withHeaders($headers)->postJson('/api/invoices', [
        'is_final_consumer' => true,
        'partner_id' => null,
        'currency' => 'USD',
        'issue_now' => false,
        'sale_condition' => 'cash',
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => null,
            'description' => 'Venta consumidor final',
            'quantity' => '1',
            'unit_price' => '50.00',
            'discount' => '0',
        ]],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.is_final_consumer', true)
        ->assertJsonPath('data.partner_id', null)
        ->assertJsonPath('data.total', 50);

    $documentId = (string) $response->json('data.id');
    $issueHeaders = [...$headers, 'Idempotency-Key' => (string) Str::uuid()];
    $this->withHeaders($issueHeaders)
        ->postJson("/api/invoices/{$documentId}/issue")
        ->assertStatus(202)
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.balance', 0);

    $xml = $this->withHeaders($headers)->get("/api/invoices/{$documentId}/xml");
    $xml->assertOk();
    expect($xml->getContent())
        ->toContain('<tipoIdentificacionComprador>07</tipoIdentificacionComprador>')
        ->toContain('<razonSocialComprador>CONSUMIDOR FINAL</razonSocialComprador>')
        ->toContain('<identificacionComprador>9999999999999</identificacionComprador>');

    $cancelHeaders = [...$headers, 'Idempotency-Key' => (string) Str::uuid()];
    $this->withHeaders($cancelHeaders)->postJson("/api/invoices/{$documentId}/cancel", [
        'reason' => 'Solicitud de anulacion posterior.',
    ])->assertStatus(409)
        ->assertJsonPath('message', 'Una factura de consumidor final emitida o transmitida al SRI no puede anularse ni modificarse con nota de crédito.');
});

it('usa la forma de pago configurada y exige habilitar el credito en la empresa', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload = invoiceRequestPayload($context, 'Venta por transferencia');

    $created = $this->withHeaders($headers)->postJson('/api/invoices', $payload)->assertCreated();
    $xml = $this->withHeaders($headers)->get('/api/invoices/'.$created->json('data.id').'/xml');
    $xml->assertOk();
    expect($xml->getContent())->toContain('<formaPago>20</formaPago>');

    $creditPayload = $payload;
    $creditPayload['sale_condition'] = 'credit';
    $creditPayload['payment_term_id'] = $context['paymentTerm']->id;
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson('/api/invoices', $creditPayload)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'La empresa no permite ventas a credito. Un administrador puede habilitarlas en Configuracion.');

    $context['company']->update(['allow_credit_sales' => true]);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $creditPayload['issue_now'] = true;
    $credit = $this->withHeaders($headers)->postJson('/api/invoices', $creditPayload)
        ->assertAccepted()
        ->assertJsonPath('data.sale_condition', 'credit')
        ->assertJsonPath('data.payment_terms_days', 30)
        ->assertJsonPath('data.payment_status', 'unpaid')
        ->assertJsonPath('data.balance', 11.2)
        ->assertJsonCount(1, 'data.receivables');

    $creditXml = $this->withHeaders($headers)->get('/api/invoices/'.$credit->json('data.id').'/xml');
    expect($creditXml->getContent())
        ->toContain('<plazo>30</plazo>')
        ->toContain('<unidadTiempo>dias</unidadTiempo>');
});

it('emite por defecto una venta al contado como pagada y sin cartera', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $payload = invoiceRequestPayload($context, 'Venta al contado');
    $payload['issue_now'] = true;

    $response = $this->withHeaders($headers)->postJson('/api/invoices', $payload)
        ->assertAccepted()
        ->assertJsonPath('data.sale_condition', 'cash')
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.paid_amount', 11.2)
        ->assertJsonPath('data.balance', 0)
        ->assertJsonCount(0, 'data.receivables');

    expect(Document::query()->findOrFail($response->json('data.id'))->receivables()->exists())->toBeFalse();
});

it('rechaza lineas manuales sin un producto registrado', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload = invoiceRequestPayload($context, 'Linea sin producto');
    $payload['items'][0]['product_id'] = null;

    $response = $this->withHeaders($headers)->postJson('/api/invoices', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Error de validacion');

    expect($response->json('error')['items.0.product_id'] ?? null)->toBeArray();
});

it('rechaza consumidor final sobre USD 50, con credito o con cliente identificado', function (): void {
    $context = buildInvoiceContext();
    $headers = authHeadersForCompany($context['company']->id);
    $base = [
        'is_final_consumer' => true,
        'partner_id' => null,
        'currency' => 'USD',
        'issue_now' => false,
        'sale_condition' => 'cash',
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => null,
            'description' => 'Venta consumidor final',
            'quantity' => '1',
            'unit_price' => '50.01',
            'discount' => '0',
        ]],
    ];

    $this->withHeaders($headers)->postJson('/api/invoices', $base)
        ->assertStatus(422)
        ->assertJsonPath('message', 'El total para consumidor final no puede superar USD 50,00. Identifica al cliente para continuar.');

    $creditHeaders = [...$headers, 'Idempotency-Key' => (string) Str::uuid()];
    $creditPayload = $base;
    $creditPayload['items'][0]['unit_price'] = '20.00';
    $creditPayload['sale_condition'] = 'credit';
    $creditPayload['payment_term_id'] = $context['paymentTerm']->id;
    $this->withHeaders($creditHeaders)->postJson('/api/invoices', $creditPayload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'La venta a consumidor final debe registrarse al contado.');

    $partnerHeaders = [...$headers, 'Idempotency-Key' => (string) Str::uuid()];
    $partnerPayload = $base;
    $partnerPayload['items'][0]['unit_price'] = '20.00';
    $partnerPayload['partner_id'] = $context['partner']->id;
    $partnerResponse = $this->withHeaders($partnerHeaders)->postJson('/api/invoices', $partnerPayload)
        ->assertStatus(422)
        ->assertJsonPath('message', 'Error de validacion');
    expect(data_get($partnerResponse->json(), 'error.partner_id'))->toBeArray();
});

function buildInvoiceContext(): array
{
    $ruc = '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);

    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Compania Demo',
        'trade_name' => 'Demo',
        'ruc' => $ruc,
        'email' => 'demo.'.Str::lower(Str::random(6)).'@example.test',
        'phone' => '0999999999',
        'address' => 'Quito',
        'environment' => 'test',
        'active' => true,
    ]);

    $partner = Partner::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Cliente Demo',
        'identification_type' => 'ci',
        'identification' => '0912345678',
        'active' => true,
    ]);

    $tax = Tax::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'IVA 12%',
        'percentage' => 12,
        'sri_code' => '2',
        'active' => true,
    ]);

    $product = Product::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Servicio',
        'description' => 'Servicio de prueba',
        'sku' => 'SERV-001',
        'type' => 'service',
        'allow_fractional_quantity' => true,
        'tax_id' => $tax->id,
        'active' => true,
    ]);

    $paymentMethod = PaymentMethod::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Transferencia',
        'sri_code' => '20',
        'active' => true,
    ]);

    $paymentTerm = PaymentTerm::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Credito 30 dias',
        'days' => 30,
        'active' => true,
    ]);

    return compact('company', 'partner', 'tax', 'product', 'paymentMethod', 'paymentTerm');
}

function invoiceRequestPayload(array $context, string $description = 'Servicio idempotente'): array
{
    return [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_now' => false,
        'payment_method_id' => $context['paymentMethod']->id,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => $description,
            'quantity' => '1',
            'unit_price' => '10',
            'discount' => '0',
        ]],
    ];
}

function authHeadersForCompany(string $companyId): array
{
    $user = User::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $companyId,
        'name' => 'Tester',
        'email' => 'tester.'.Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'),
        'active' => true,
    ]);

    assignInvoicePermissions($user);

    $token = JWTAuth::fromUser($user);

    return [
        'Authorization' => "Bearer {$token}",
        'Idempotency-Key' => (string) Str::uuid(),
    ];
}

function assignInvoicePermissions(User $user): void
{
    $permissions = collect([
        'documents.create',
        'documents.read',
        'documents.update',
        'documents.issue',
        'documents.cancel',
    ])->map(function (string $name) {
        return Permission::query()->firstOrCreate(
            ['name' => $name],
            [
                'id' => (string) Str::uuid(),
                'description' => $name,
                'active' => true,
            ]
        );
    });

    $role = Role::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Facturador Test '.Str::lower(Str::random(6)),
        'active' => true,
    ]);

    $role->permissions()->sync($permissions->pluck('id')->all());
    $user->roles()->sync([$role->id]);
}

function decryptSignerField(string $encryptedBase64, string $ivBase64, string $binarySecret): string
{
    $encryptedRaw = base64_decode($encryptedBase64, true);
    $iv = base64_decode($ivBase64, true);

    if (! is_string($encryptedRaw) || ! is_string($iv) || strlen($encryptedRaw) <= 16) {
        throw new RuntimeException('Payload cifrado invalido en prueba.');
    }

    $tag = substr($encryptedRaw, -16);
    $cipherText = substr($encryptedRaw, 0, -16);

    $plainText = openssl_decrypt(
        $cipherText,
        resolveAesGcmCipherForKey($binarySecret),
        $binarySecret,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if (! is_string($plainText)) {
        throw new RuntimeException('No se pudo desencriptar payload en prueba.');
    }

    return $plainText;
}

function resolveAesGcmCipherForKey(string $binarySecret): string
{
    return match (strlen($binarySecret)) {
        16 => 'aes-128-gcm',
        24 => 'aes-192-gcm',
        32 => 'aes-256-gcm',
        default => throw new RuntimeException('Longitud de llave invalida en prueba.'),
    };
}
