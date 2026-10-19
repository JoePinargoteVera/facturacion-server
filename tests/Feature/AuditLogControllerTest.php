<?php

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('returns audit records only for the authenticated administrator company', function (): void {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id]);
    $admin->roles()->attach(Role::query()->create(['name' => 'Admin', 'active' => true]));
    $own = AuditLog::query()->create([
        'company_id' => $company->id, 'user_id' => $admin->id,
        'action' => 'updated', 'table_name' => 'products',
        'new_data' => ['name' => 'Producto propio'],
    ]);
    $foreign = AuditLog::query()->create([
        'company_id' => $otherCompany->id, 'action' => 'updated', 'table_name' => 'products',
        'new_data' => ['name' => 'Producto de otra empresa'],
    ]);
    $unassigned = AuditLog::query()->create([
        'company_id' => null, 'action' => 'updated', 'table_name' => 'products',
    ]);

    $response = $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/logs')->assertOk();
    $rows = collect($response->json('data'));

    expect($rows->pluck('id'))->toContain($own->id)
        ->not->toContain($foreign->id)
        ->not->toContain($unassigned->id);
    expect($rows->every(fn (array $row): bool => $row['company_id'] === $company->id))->toBeTrue();
});

it('does not expose a responsible user from a different company', function (): void {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $admin = User::factory()->create(['company_id' => $company->id]);
    $foreignUser = User::factory()->create(['company_id' => $otherCompany->id]);
    $admin->roles()->attach(Role::query()->create(['name' => 'Admin', 'active' => true]));
    $log = AuditLog::query()->create([
        'company_id' => $company->id, 'user_id' => $foreignUser->id,
        'action' => 'updated', 'table_name' => 'products',
    ]);

    $response = $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/logs')->assertOk();
    $row = collect($response->json('data'))->firstWhere('id', $log->id);
    expect($row)->not->toBeNull()->and($row['user'])->toBeNull();
});

it('rejects audit access for a non-administrator', function (): void {
    $user = User::factory()->create();
    $this->withToken(JWTAuth::fromUser($user))->getJson('/api/logs')->assertForbidden();
});
