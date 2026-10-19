<?php

use App\Models\Company;
use App\Models\CashRegister;
use App\Models\PaymentMethod;
use App\Models\DigitalCertificate;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\Tax;
use App\Models\Warehouse;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('creates a new company during registration instead of accepting company or role identifiers', function (): void {
    $existingCompany = Company::factory()->create();
    $existingRole = Role::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Existing role',
        'active' => true,
    ]);

    $this->postJson('/api/auth/register', [
        'name' => 'Intruso',
        'email' => 'intruso@example.test',
        'password' => 'password-seguro',
        'company_name' => 'Empresa nueva',
        'company_ruc' => '1799999999001',
        'company_id' => $existingCompany->id,
        'role_id' => $existingRole->id,
    ])->assertUnprocessable()
        ->assertJsonStructure([
            'error' => ['company_id', 'role_id'],
        ]);

    expect(User::query()->where('email', 'intruso@example.test')->exists())->toBeFalse();

    $response = $this->postJson('/api/auth/register', [
        'name' => 'Propietaria',
        'email' => 'owner@example.test',
        'password' => 'password-seguro',
        'company_name' => 'Tenant seguro',
        'company_ruc' => '1799999999002',
    ])->assertCreated()
        ->assertJsonPath('user.email', 'owner@example.test')
        ->assertJsonPath('user.is_admin', true);

    $user = User::query()->withoutGlobalScopes()->where('email', 'owner@example.test')->firstOrFail();

    expect($user->company_id)->not->toBe($existingCompany->id)
        ->and($user->company->ruc)->toBe('1799999999002')
        ->and($user->roles()->where('name', 'Admin')->exists())->toBeTrue()
        ->and($response->json('token'))->toBeString();

    $warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $user->company_id)->firstOrFail();
    $register = CashRegister::withoutGlobalScopes()->where('company_id', $user->company_id)->firstOrFail();
    $paymentMethod = PaymentMethod::withoutGlobalScopes()->where('company_id', $user->company_id)->firstOrFail();
    $tax = Tax::withoutGlobalScopes()->where('company_id', $user->company_id)->firstOrFail();

    expect($warehouse->is_default)->toBeTrue()
        ->and($register->code)->toBe('CAJ-001')
        ->and($register->warehouse_id)->toBe($warehouse->id)
        ->and($paymentMethod->type)->toBe('cash')
        ->and($tax->sri_code)->toBe('4');
});

it('requires authentication for setup endpoints and never trusts a requested company id', function (): void {
    $companyA = Company::factory()->create();
    $companyB = Company::factory()->create();
    $user = User::factory()->for($companyA)->create();

    $adminRole = Role::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Admin',
        'active' => true,
    ]);
    $user->roles()->attach($adminRole->id);

    DigitalCertificate::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $companyB->id,
        'file' => 'certificate-b',
        'password_encrypted' => 'encrypted',
        'active' => true,
        'is_active' => true,
        'expires_at' => now()->addYear()->toDateString(),
    ]);

    $this->getJson('/api/setup/companies')->assertUnauthorized();

    $headers = [
        'Authorization' => 'Bearer '.JWTAuth::fromUser($user),
    ];

    $this->withHeaders($headers)
        ->getJson("/api/setup/companies?company_id={$companyB->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $companyA->id);

    $this->withHeaders($headers)
        ->getJson("/api/setup/certificates?company_id={$companyB->id}")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('keeps the facturador role out of product creation and reports', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $company = Company::factory()->create();
    $user = User::factory()->for($company)->create();
    $facturador = Role::query()->where('name', 'Facturador')->firstOrFail();
    $user->roles()->attach($facturador->id);

    $headers = [
        'Authorization' => 'Bearer '.JWTAuth::fromUser($user),
    ];

    expect($facturador->permissions()->where('name', 'products.read')->exists())->toBeTrue()
        ->and($facturador->permissions()->where('name', 'products.create')->exists())->toBeFalse()
        ->and($facturador->permissions()->where('name', 'reports.view')->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'cash.registers.manage')->value('description'))
        ->toBe('Crea y modifica cajas en Administración.');

    $this->withHeaders($headers)
        ->getJson('/api/products')
        ->assertOk();

    $this->withHeaders($headers)
        ->postJson('/api/products', [])
        ->assertForbidden();

    $this->withHeaders($headers)
        ->getJson('/api/reports/analytics')
        ->assertForbidden();
});
