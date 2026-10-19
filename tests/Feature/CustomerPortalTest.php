<?php

use App\Mail\CustomerPortalVerificationMail;
use App\Models\Company;
use App\Models\CustomerPortalAccount;
use App\Models\Document;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Promotion;
use App\Models\Tax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('permite registrarse, confirmar el correo e iniciar y cerrar sesión', function (): void {
    Mail::fake();
    [$company, $partner, $invoice] = portalInvoice('1712345678', 'client@example.test');
    portalInvoice('1799999999001', 'other@example.test');

    $this->postJson('/api/portal/register', [
        'identification' => '1712345678',
        'email' => 'CLIENT@example.test',
        'password' => 'Secret123!',
        'password_confirmation' => 'Secret123!',
    ])->assertCreated();

    $token = null;
    Mail::assertSent(CustomerPortalVerificationMail::class, function (CustomerPortalVerificationMail $mail) use (&$token): bool {
        parse_str((string) parse_url($mail->verificationUrl, PHP_URL_QUERY), $query);
        $token = $query['token'] ?? null;

        return is_string($token) && strlen($token) === 64;
    });

    $this->postJson('/api/portal/login', ['email' => 'client@example.test', 'password' => 'Secret123!'])->assertForbidden();
    $this->postJson('/api/portal/email/verify', ['token' => $token])->assertOk();
    $login = $this->postJson('/api/portal/login', ['email' => 'CLIENT@example.test', 'password' => 'Secret123!'])
        ->assertOk()->assertJsonStructure(['access_token', 'refresh_token', 'expires_at', 'customer' => ['id', 'identification', 'email']]);
    $accessToken = $login->json('access_token');
    $refreshToken = $login->json('refresh_token');

    $this->withHeader('Authorization', 'Bearer '.$accessToken)
        ->getJson('/api/portal/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'client@example.test');

    $this->withHeader('Authorization', 'Bearer '.$accessToken)
        ->getJson('/api/portal/documents')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $invoice->id)
        ->assertJsonPath('data.0.issuer.ruc', $company->ruc);

    $renewed = $this->postJson('/api/portal/refresh', ['refresh_token' => $refreshToken])
        ->assertOk()
        ->assertJsonStructure(['access_token', 'refresh_token', 'expires_at', 'customer']);
    $this->withHeader('Authorization', 'Bearer '.$accessToken)->getJson('/api/portal/documents')->assertUnauthorized();
    $accessToken = $renewed->json('access_token');

    $this->postJson('/api/portal/email/verify', ['token' => $token])->assertUnprocessable();
    $this->withHeader('Authorization', 'Bearer '.$accessToken)->postJson('/api/portal/logout')->assertOk();
    $this->withHeader('Authorization', 'Bearer '.$accessToken)->getJson('/api/portal/documents')->assertUnauthorized();
    expect(CustomerPortalAccount::query()->where('email', 'client@example.test')->whereNotNull('email_verified_at')->exists())->toBeTrue();
    expect($partner->email)->toBe('client@example.test');
});

it('no revela si una identidad no coincide y permite consumidor final solo por clave autorizada', function (): void {
    Mail::fake();
    $this->postJson('/api/portal/register', [
        'identification' => '1712345678',
        'email' => 'unknown@example.test',
        'password' => 'Secret123!',
        'password_confirmation' => 'Secret123!',
    ])->assertUnprocessable();
    Mail::assertNothingSent();

    [, , $invoice] = portalInvoice('9999999999999', null, true);
    $this->postJson('/api/portal/consumer-final/verify', ['access_key' => $invoice->access_key])
        ->assertOk()
        ->assertJsonPath('data.id', $invoice->id);
});

it('aísla documentos y perfil por el partner vinculado a la cuenta', function (): void {
    Mail::fake();
    [, $partner, $invoice] = portalInvoice('1711111111', 'owner@example.test');
    [, , $foreignInvoice] = portalInvoice('1722222222', 'other-owner@example.test');
    $token = registeredPortalToken($this, '1711111111', 'owner@example.test');

    $this->withToken($token)->getJson('/api/portal/dashboard')->assertOk()->assertJsonPath('data.authorized_documents', 1);
    $this->withToken($token)->getJson('/api/portal/documents/'.$invoice->id)
        ->assertOk()
        ->assertJsonPath('data.id', $invoice->id)
        ->assertJsonPath('data.ride.document.access_key', $invoice->access_key)
        ->assertJsonPath('data.ride.buyer.identification', $partner->identification)
        ->assertJsonPath('data.ride.totals.total', '11.50');
    $this->withToken($token)->getJson('/api/portal/documents/'.$foreignInvoice->id)->assertNotFound();
    $this->withToken($token)->putJson('/api/portal/profile', ['email' => 'contact@example.test', 'phone' => '0999999999', 'address' => 'Nueva dirección'])
        ->assertOk()->assertJsonPath('data.access_email', 'owner@example.test');
    expect($partner->refresh()->email)->toBe('contact@example.test');
});

it('recalcula una cotización sin persistir documentos y detecta productos inactivos', function (): void {
    Mail::fake();
    [$company] = portalInvoice('1733333333', 'quote@example.test');
    $token = registeredPortalToken($this, '1733333333', 'quote@example.test');
    $tax = Tax::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'IVA 15%', 'percentage' => 15, 'sri_code' => '2', 'active' => true]);
    $product = Product::withoutGlobalScopes()->create(['company_id' => $company->id, 'name' => 'Servicio portal', 'type' => 'service', 'track_inventory' => false, 'allow_fractional_quantity' => true, 'active' => true, 'tax_id' => $tax->id, 'tax_included' => false]);
    ProductPrice::withoutGlobalScopes()->create(['company_id' => $company->id, 'product_id' => $product->id, 'type' => 'sale', 'price' => 10, 'currency' => 'USD', 'active' => true]);
    $before = Document::withoutGlobalScopes()->count();

    $this->withToken($token)->postJson('/api/portal/quote/preview', ['items' => [['product_id' => $product->id, 'quantity' => 2]]])
        ->assertOk()->assertJsonPath('data.totals.total', '23.00')->assertJsonPath('data.unavailable_items', []);
    expect(Document::withoutGlobalScopes()->count())->toBe($before);

    $product->update(['active' => false]);
    $this->withToken($token)->postJson('/api/portal/quote/preview', ['items' => [['product_id' => $product->id, 'quantity' => 1]]])
        ->assertOk()->assertJsonPath('data.totals', null)->assertJsonPath('data.unavailable_items.0.reason', 'inactive');
});

it('muestra en el catálogo el precio unitario promocional que aplica a la cotización', function (): void {
    Mail::fake();
    [$company] = portalInvoice('1744444444', 'offers@example.test');
    $token = registeredPortalToken($this, '1744444444', 'offers@example.test');
    $product = Product::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'name' => 'Artículo en oferta', 'type' => 'product',
        'track_inventory' => false, 'active' => true,
    ]);
    ProductPrice::withoutGlobalScopes()->create([
        'company_id' => $company->id, 'product_id' => $product->id, 'type' => 'sale',
        'price' => 10, 'currency' => 'USD', 'active' => true,
    ]);
    Promotion::query()->create([
        'company_id' => $company->id, 'name' => 'Oferta del mes', 'active' => true,
        'scope' => 'product', 'product_id' => $product->id, 'kind' => 'percent', 'value' => 25,
        'starts_at' => now()->subDay(), 'ends_at' => now()->addDay(),
    ]);

    $this->withToken($token)->getJson('/api/portal/catalog/products')
        ->assertOk()->assertJsonPath('data.0.price', '10.000000')
        ->assertJsonPath('data.0.promotional_price', '7.50');
    $this->withToken($token)->getJson('/api/portal/catalog/products/'.$product->id)
        ->assertOk()->assertJsonPath('data.promotional_price', '7.50');
    $this->withToken($token)->postJson('/api/portal/quote/preview', [
        'items' => [['product_id' => $product->id, 'quantity' => 1]],
    ])->assertOk()->assertJsonPath('data.totals.total', '7.50')
        ->assertJsonPath('data.lines.0.promotion_rules.0.kind', 'percent')
        ->assertJsonPath('data.lines.0.promotion_rules.0.value', '25.00');
});

/** @return array{Company, Partner, Document} */
function portalInvoice(string $identification, ?string $email, bool $finalConsumer = false): array
{
    $company = Company::factory()->create();
    $partner = Partner::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => $finalConsumer ? 'CONSUMIDOR FINAL' : 'Cliente Portal',
        'identification_type' => $finalConsumer ? 'ruc' : 'ci',
        'identification' => $identification,
        'email' => $email,
        'active' => true,
    ]);
    $accessKey = str_pad((string) random_int(1, 999999), 49, '0', STR_PAD_LEFT);
    $invoice = Document::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'partner_id' => $partner->id,
        'type' => 'invoice',
        'number' => '001-001-000000001',
        'access_key' => $accessKey,
        'issue_date' => today(),
        'status' => 'authorized',
        'sri_status' => 'authorized',
        'is_final_consumer' => $finalConsumer,
        'subtotal' => 10,
        'tax_total' => 1.5,
        'total' => 11.5,
        'currency' => 'USD',
        'sri_authorization_date' => now(),
        'sri_response' => ['RespuestaAutorizacionComprobante' => ['autorizaciones' => ['autorizacion' => [
            'estado' => 'AUTORIZADO',
            'numeroAutorizacion' => $accessKey,
            'fechaAutorizacion' => now()->toIso8601String(),
            'comprobante' => '<factura id="comprobante" version="1.1.0"><infoTributaria/></factura>',
        ]]]],
    ]);

    return [$company, $partner, $invoice];
}

function registeredPortalToken($test, string $identification, string $email): string
{
    $test->postJson('/api/portal/register', ['identification' => $identification, 'email' => $email, 'password' => 'Secret123!', 'password_confirmation' => 'Secret123!'])->assertCreated();
    $token = null;
    Mail::assertSent(CustomerPortalVerificationMail::class, function (CustomerPortalVerificationMail $mail) use ($email, &$token): bool {
        if (! str_contains($mail->verificationUrl, 'token=') || $mail->hasTo($email) === false) {
            return false;
        }
        parse_str((string) parse_url($mail->verificationUrl, PHP_URL_QUERY), $query);
        $token = $query['token'] ?? null;

        return true;
    });
    $test->postJson('/api/portal/email/verify', ['token' => $token])->assertOk();

    return (string) $test->postJson('/api/portal/login', ['email' => $email, 'password' => 'Secret123!'])->assertOk()->json('access_token');
}
