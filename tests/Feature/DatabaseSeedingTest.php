<?php

use App\Models\CashRegister;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Tax;
use App\Models\User;
use App\Models\Warehouse;
use App\Tenancy\TenantContext;
use Database\Seeders\CompanyDefaultsSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('does not create a company or an administrator when running database seeders', function (): void {
    $this->seed(DatabaseSeeder::class);

    expect(Company::withoutGlobalScopes()->count())->toBe(0)
        ->and(User::withoutGlobalScopes()->count())->toBe(0);
});

it('creates one set of operational defaults for each registered company', function (): void {
    $company = Company::factory()->create();

    $this->seed(CompanyDefaultsSeeder::class);
    $this->seed(CompanyDefaultsSeeder::class);

    $warehouse = Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    $register = CashRegister::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    $paymentMethod = PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();
    $tax = Tax::withoutGlobalScopes()->where('company_id', $company->id)->firstOrFail();

    expect(Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1)
        ->and($warehouse->name)->toBe('Bodega principal')
        ->and($warehouse->is_default)->toBeTrue()
        ->and($warehouse->active)->toBeTrue()
        ->and(CashRegister::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1)
        ->and($register->name)->toBe('Caja principal')
        ->and($register->code)->toBe('CAJ-001')
        ->and($register->warehouse_id)->toBe($warehouse->id)
        ->and($register->active)->toBeTrue()
        ->and($paymentMethod->name)->toBe('Efectivo')
        ->and($paymentMethod->sri_code)->toBe('01')
        ->and($paymentMethod->type)->toBe('cash')
        ->and($paymentMethod->affects_cash)->toBeTrue()
        ->and(Tax::withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1)
        ->and($tax->name)->toBe('IVA 15%')
        ->and((float) $tax->percentage)->toBe(15.0)
        ->and($tax->sri_code)->toBe('4')
        ->and($tax->active)->toBeTrue();
});

it('repairs a legacy administrator role without creating a seeded user', function (): void {
    $company = Company::factory()->create();
    $user = User::factory()->for($company)->create();
    $roleId = (string) Str::uuid();

    DB::table('roles')->insert([
        'id' => $roleId,
        'company_id' => null,
        'name' => 'Admin',
        'description' => 'Rol heredado',
        'active' => true,
        'is_system' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $user->roles()->attach($roleId);

    $this->seed(RolesAndPermissionsSeeder::class);

    $tenantResult = app(TenantContext::class)->run(
        (string) $user->company_id,
        fn (): array => [
            'role_ids' => $user->roles()->pluck('roles.id')->all(),
            'is_admin' => $user->isAdmin(),
        ],
    );

    expect(DB::table('roles')->where('id', $roleId)->value('is_system'))->toBeTruthy()
        ->and($tenantResult['role_ids'])->toBe([$roleId])
        ->and($tenantResult['is_admin'])->toBeTrue()
        ->and(User::withoutGlobalScopes()->count())->toBe(1);

    $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($user))
        ->getJson('/api/companies')
        ->assertOk();
});
