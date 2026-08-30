<?php

use App\Models\Company;
use App\Models\User;
use App\Tenancy\TenantContext;
use Database\Seeders\CompanySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('creates the company and its administrator idempotently', function (): void {
    $this->seed(CompanySeeder::class);
    $this->seed(CompanySeeder::class);

    $company = Company::query()->where('ruc', '0201797321001')->firstOrFail();
    $admin = User::withoutGlobalScopes()
        ->where('email', 'joepinargote@gmail.com')
        ->firstOrFail();

    expect(Company::query()->where('ruc', '0201797321001')->count())->toBe(1)
        ->and(User::withoutGlobalScopes()->where('email', 'joepinargote@gmail.com')->count())->toBe(1)
        ->and($company->trade_name)->toBe('DESPENSA LOS PANAS')
        ->and($admin->company_id)->toBe($company->id)
        ->and($admin->active)->toBeTrue()
        ->and(Hash::check('123456', $admin->password))->toBeTrue()
        ->and($admin->isAdmin())->toBeTrue();
});

it('repairs a legacy administrator role hidden by the tenant scope', function (): void {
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

    $this->seed(CompanySeeder::class);

    $admin = User::withoutGlobalScopes()
        ->where('email', 'joepinargote@gmail.com')
        ->firstOrFail();
    $tenantResult = app(TenantContext::class)->run(
        (string) $admin->company_id,
        fn (): array => [
            'role_ids' => $admin->roles()->pluck('roles.id')->all(),
            'is_admin' => $admin->isAdmin(),
        ],
    );

    expect(DB::table('roles')->where('id', $roleId)->value('is_system'))->toBeTruthy()
        ->and($tenantResult['role_ids'])->toBe([$roleId])
        ->and($tenantResult['is_admin'])->toBeTrue();

    $this->withHeader('Authorization', 'Bearer '.JWTAuth::fromUser($admin))
        ->getJson('/api/companies')
        ->assertOk();
});
