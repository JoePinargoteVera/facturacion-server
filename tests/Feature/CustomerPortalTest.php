<?php

use App\Mail\CustomerPortalVerificationMail;
use App\Models\Company;
use App\Models\Document;
use App\Models\Partner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

it('crea una sesión temporal solo después de validar identificación y correo', function (): void {
    Mail::fake();
    [$company, $partner, $invoice] = portalInvoice('1712345678', 'client@example.test');
    portalInvoice('1799999999001', 'other@example.test');

    $this->postJson('/api/portal/access/request', [
        'identification' => '1712345678',
        'email' => 'CLIENT@example.test',
    ])->assertStatus(202);

    $token = null;
    Mail::assertQueued(CustomerPortalVerificationMail::class, function (CustomerPortalVerificationMail $mail) use (&$token): bool {
        parse_str((string) parse_url($mail->verificationUrl, PHP_URL_QUERY), $query);
        $token = $query['token'] ?? null;

        return is_string($token) && strlen($token) === 64;
    });

    $verified = $this->postJson('/api/portal/access/verify', ['token' => $token])
        ->assertOk()
        ->assertJsonStructure(['access_token', 'expires_at']);
    $accessToken = $verified->json('access_token');

    $this->withHeader('Authorization', 'Bearer '.$accessToken)
        ->getJson('/api/portal/documents')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $invoice->id)
        ->assertJsonPath('data.0.issuer.ruc', $company->ruc);

    $this->postJson('/api/portal/access/verify', ['token' => $token])->assertUnprocessable();
    expect($partner->email)->toBe('client@example.test');
});

it('no revela si una identidad no coincide y permite consumidor final solo por clave autorizada', function (): void {
    Mail::fake();
    $this->postJson('/api/portal/access/request', [
        'identification' => '1712345678',
        'email' => 'unknown@example.test',
    ])->assertStatus(202);
    Mail::assertNothingQueued();

    [, , $invoice] = portalInvoice('9999999999999', null, true);
    $this->postJson('/api/portal/consumer-final/verify', ['access_key' => $invoice->access_key])
        ->assertOk()
        ->assertJsonPath('data.id', $invoice->id);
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
