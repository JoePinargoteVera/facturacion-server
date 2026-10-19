<?php

use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

it('preserves catalogue defaults and partial updates through the shared action', function (): void {
    $registration = $this->postJson('/api/auth/register', [
        'name' => 'Selecta', 'email' => 'catalog@example.test', 'password' => 'password-seguro',
        'company_name' => 'La Selecta', 'company_ruc' => '1799999999002',
    ])->assertCreated();
    $headers = ['Authorization' => 'Bearer '.$registration->json('token')];
    $record = $this->withHeaders($headers)->postJson('/api/setup/payment-methods', [
        'name' => 'Pago especial', 'sri_code' => '20', 'active' => true,
    ])->assertCreated()->assertJsonPath('data.type', 'other')
        ->assertJsonPath('data.affects_cash', false)->assertJsonPath('data.requires_reference', false);
    $id = $record->json('data.id');
    $this->withHeaders($headers)->putJson('/api/setup/payment-methods/'.$id, ['active' => false])
        ->assertOk()->assertJsonPath('data.active', false)->assertJsonPath('data.name', 'Pago especial');
    $this->withHeaders($headers)->postJson('/api/setup/payment-methods', [
        'name' => 'Pago especial', 'sri_code' => '20', 'active' => true,
    ])->assertUnprocessable();
});

it('enforces the company boundary in the persistence adapter independently of HTTP', function (): void {
    $first = Company::factory()->create();
    $second = Company::factory()->create();
    app(TenantContext::class)->activate((string) $first->id);
    $store = app(CompanyCatalogStore::class);
    $record = $store->create(new CatalogDefinition(PaymentMethod::class), (string) $first->id, [
        'name' => 'Pago privado', 'sri_code' => '20', 'active' => true,
        'company_id' => (string) $second->id,
    ]);
    expect((string) $record->company_id)->toBe((string) $first->id);
    expect(fn () => $store->update($record, (string) $second->id, ['name' => 'Otro nombre']))
        ->toThrow(HttpException::class);
    expect($record->fresh()->name)->toBe('Pago privado');
});
