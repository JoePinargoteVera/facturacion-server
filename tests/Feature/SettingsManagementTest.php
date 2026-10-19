<?php

use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\Tax;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('allows an administrator to edit its company and manage inactive taxes', function (): void {
    $registration = $this->postJson('/api/auth/register', [
        'name' => 'Administradora',
        'email' => 'settings-admin@example.test',
        'password' => 'password-seguro',
        'company_name' => 'Empresa configurable',
        'company_ruc' => '1790012345001',
    ])->assertCreated();

    $headers = ['Authorization' => 'Bearer '.$registration->json('token')];
    $companyId = (string) $registration->json('user.company_id');

    $createdTax = $this->withHeaders($headers)->postJson('/api/taxes', [
        'company_id' => $companyId,
        'name' => 'IVA cero',
        'percentage' => 0,
        'sri_code' => '0',
        'active' => false,
    ])->assertCreated()
        ->assertJsonPath('data.active', false);

    $taxId = (string) $createdTax->json('data.id');
    expect(Tax::withoutGlobalScopes()->findOrFail($taxId)->active)->toBeFalse();

    $this->withHeaders($headers)->putJson("/api/taxes/{$taxId}", [
        'active' => true,
    ])->assertOk()
        ->assertJsonPath('data.active', true);

    $this->withHeaders($headers)->putJson("/api/companies/{$companyId}", [
        'name' => 'Empresa configurable',
        'ruc' => '1790012345001',
        'phone' => '022555555',
        'environment' => 'test',
        'allow_credit_sales' => true,
    ])->assertOk()
        ->assertJsonPath('data.phone', '022555555')
        ->assertJsonPath('data.ruc', '1790012345001')
        ->assertJsonPath('data.allow_credit_sales', true);

    $paymentMethod = $this->withHeaders($headers)->postJson('/api/setup/payment-methods', [
        'name' => 'Transferencia',
        'sri_code' => '20',
        'active' => true,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Transferencia')
        ->assertJsonPath('data.sri_code', '20');

    $paymentMethodId = (string) $paymentMethod->json('data.id');
    $this->withHeaders($headers)->putJson("/api/setup/payment-methods/{$paymentMethodId}", [
        'active' => false,
    ])->assertOk()
        ->assertJsonPath('data.active', false);

    expect(PaymentMethod::withoutGlobalScopes()->findOrFail($paymentMethodId)->active)->toBeFalse();

    $paymentTerm = $this->withHeaders($headers)->postJson('/api/setup/payment-terms', [
        'name' => 'Credito 30 dias',
        'days' => 30,
        'active' => true,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Credito 30 dias')
        ->assertJsonPath('data.days', 30);

    $paymentTermId = (string) $paymentTerm->json('data.id');
    $this->withHeaders($headers)->putJson("/api/setup/payment-terms/{$paymentTermId}", [
        'active' => false,
    ])->assertOk()
        ->assertJsonPath('data.active', false);

    expect(PaymentTerm::withoutGlobalScopes()->findOrFail($paymentTermId)->active)->toBeFalse();

    $warehouse = $this->withHeaders($headers)->postJson('/api/warehouses', [
        'name' => 'Bodega secundaria',
        'location' => 'Planta baja',
        'active' => true,
    ])->assertCreated()
        ->assertJsonPath('data.name', 'Bodega secundaria')
        ->assertJsonPath('data.location', 'Planta baja')
        ->assertJsonPath('data.active', true);

    $warehouseId = (string) $warehouse->json('data.id');
    $this->withHeaders($headers)->putJson("/api/warehouses/{$warehouseId}", [
        'active' => false,
    ])->assertOk()
        ->assertJsonPath('data.active', false);

    $this->withHeaders($headers)->getJson('/api/warehouses')->assertOk()->assertJsonCount(1, 'data');
    $this->withHeaders($headers)->getJson('/api/warehouses?include_inactive=1')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonFragment(['id' => $warehouseId, 'active' => false]);

    expect(Warehouse::withoutGlobalScopes()->findOrFail($warehouseId)->location)->toBe('Planta baja');
});
