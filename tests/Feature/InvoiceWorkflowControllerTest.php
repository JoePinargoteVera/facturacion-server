<?php

use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Tax;
use App\Models\User;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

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
    config()->set('services.xml_signer.request_crypto_enabled', false);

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

    Http::assertSent(function (Request $request) use ($certificateBinary, $certificatePassword, $keyPassword) {
        $payload = $request->data();
        $material = $payload['signerMaterial'] ?? null;

        expect($request->url())->toBe('http://signer.test/api/sign');
        expect($material)->toBeArray();
        expect($material['keystoreBase64'] ?? null)->toBe(base64_encode($certificateBinary));
        expect($material['keystorePassword'] ?? null)->toBe($certificatePassword);
        expect($material['keyPassword'] ?? null)->toBe($keyPassword);
        expect($material['alias'] ?? null)->toBe('archivo-local');
        expect($material['keystoreType'] ?? null)->toBe('pkcs12');
        expect($material['fullChain'] ?? null)->toBeFalse();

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

    $this->mock(SriService::class, function (MockInterface $mock) {
        $mock->shouldReceive('process')
            ->once()
            ->andReturnUsing(fn (Document $document) => $document->fresh());
    });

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

    $response->assertCreated();

    $sequence = Sequence::query()
        ->where('company_id', $context['company']->id)
        ->where('document_type', 'invoice')
        ->first();

    expect($sequence)->not->toBeNull();
    expect($sequence?->establishment)->toBe('001');
    expect($sequence?->emission_point)->toBe('001');
    expect((int) $sequence?->current_number)->toBe(0);
});

it('incrementa la secuencia solo cuando la factura se autoriza', function () {
    $context = buildInvoiceContext();
    $invoiceService = app(InvoiceService::class);

    $numberData = $invoiceService->reserveInvoiceNumberData($context['company']->id);

    expect($numberData['sequential'])->toBe('000000001');
    expect(Sequence::query()->count())->toBe(1);
    expect((int) Sequence::query()->first()->current_number)->toBe(0);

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
        'tax_id' => $tax->id,
        'active' => true,
    ]);

    return compact('company', 'partner', 'tax', 'product');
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
    ];
}

function assignInvoicePermissions(User $user): void
{
    $permissions = collect([
        'documents.create',
        'documents.read',
        'documents.issue',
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
