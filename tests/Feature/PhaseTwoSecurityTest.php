<?php

use App\Mail\CompanyInvitationMail;
use App\Models\Category;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('aplica el tenant antes del route binding y rechaza asociaciones de otra empresa', function (): void {
    [$companyA, $userA, $headers] = phaseTwoAdminContext('tenant-a@example.test');
    $companyB = Company::factory()->create();

    $partnerB = Partner::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'type' => 'customer',
        'name' => 'Partner B',
        'identification_type' => 'ruc',
        'identification' => '1790000000002',
        'active' => true,
    ]);
    $categoryB = app(TenantContext::class)->run((string) $companyB->id, fn () => Category::query()->create([
        'name' => 'Categoria B',
        'active' => true,
    ]));
    $productB = Product::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'name' => 'Producto B',
        'sku' => 'B-1',
        'category_id' => $categoryB->id,
        'type' => 'product',
        'active' => true,
    ]);
    $expenseCategoryB = ExpenseCategory::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'name' => 'Gasto B',
        'active' => true,
    ]);
    $expenseB = Expense::withoutGlobalScopes()->create([
        'company_id' => $companyB->id,
        'expense_category_id' => $expenseCategoryB->id,
        'description' => 'Solo B',
        'expense_date' => today(),
        'currency' => 'USD',
        'subtotal' => 10,
        'tax_total' => 0,
        'total' => 10,
        'paid_amount' => 0,
        'balance' => 10,
        'status' => 'pending',
    ]);

    $this->withHeaders($headers)->getJson("/api/partners/{$partnerB->id}")->assertNotFound();
    $this->withHeaders($headers)->getJson("/api/products/{$productB->id}")->assertNotFound();
    $this->withHeaders($headers)->getJson("/api/expenses/{$expenseB->id}")->assertNotFound();
    $this->withHeaders($headers)->getJson("/api/companies/{$companyB->id}")->assertNotFound();

    $this->withHeaders($headers)->postJson('/api/products', [
        'company_id' => $companyB->id,
        'name' => 'Intento cruzado',
        'category_id' => $categoryB->id,
        'type' => 'product',
    ])->assertUnprocessable()->assertJsonStructure(['error' => ['category_id']]);

    expect(Product::withoutGlobalScopes()->where('company_id', $companyA->id)->where('name', 'Intento cruzado')->exists())->toBeFalse()
        ->and($userA->company_id)->toBe($companyA->id);
});

it('crea invitaciones de un solo uso con rol permitido y bloquea roles de otro tenant', function (): void {
    Mail::fake();
    [$companyA, , $headers] = phaseTwoAdminContext('owner-a@example.test');
    $companyB = Company::factory()->create();
    $tenantContext = app(TenantContext::class);

    $memberRole = $tenantContext->run((string) $companyA->id, fn () => Role::query()->create([
        'name' => 'Operador',
        'active' => true,
    ]));
    $foreignRole = $tenantContext->run((string) $companyB->id, fn () => Role::query()->create([
        'name' => 'Privilegiado',
        'active' => true,
    ]));

    $this->withHeaders($headers)->postJson('/api/invitations', [
        'email' => 'intruso@example.test',
        'role_id' => $foreignRole->id,
    ])->assertUnprocessable();

    $created = $this->withHeaders($headers)->postJson('/api/invitations', [
        'email' => 'member@example.test',
        'role_id' => $memberRole->id,
    ])->assertCreated();
    $token = $created->json('invitation_token');

    Mail::assertSent(CompanyInvitationMail::class, fn (CompanyInvitationMail $mail): bool => $mail->hasTo('member@example.test'));

    $this->getJson("/api/auth/invitations/{$token}")
        ->assertOk()
        ->assertJsonPath('data.email', 'member@example.test')
        ->assertJsonPath('data.company.id', $companyA->id);

    $this->postJson('/api/auth/invitations/accept', [
        'token' => $token,
        'name' => 'Miembro',
        'password' => 'password-seguro',
        'password_confirmation' => 'password-seguro',
    ])->assertCreated()->assertJsonPath('user.is_admin', false);

    $member = User::withoutGlobalScopes()->where('email', 'member@example.test')->firstOrFail();
    expect($member->company_id)->toBe($companyA->id)
        ->and($member->roles()->pluck('roles.id')->all())->toBe([$memberRole->id]);

    $this->postJson('/api/auth/invitations/accept', [
        'token' => $token,
        'name' => 'Reuso',
        'password' => 'password-seguro',
        'password_confirmation' => 'password-seguro',
    ])->assertUnprocessable();
});

it('permite gestionar el enlace, rol y cancelacion de invitaciones pendientes', function (): void {
    Mail::fake();
    [$company, , $headers] = phaseTwoAdminContext('invitation-admin@example.test');
    $tenantContext = app(TenantContext::class);
    $firstRole = $tenantContext->run((string) $company->id, fn () => Role::query()->create(['name' => 'Ventas', 'active' => true]));
    $secondRole = $tenantContext->run((string) $company->id, fn () => Role::query()->create(['name' => 'Supervisor', 'active' => true]));

    $created = $this->withHeaders($headers)->postJson('/api/invitations', [
        'email' => 'pending@example.test',
        'role_id' => $firstRole->id,
    ])->assertCreated();
    $invitationId = $created->json('data.id');
    $token = $created->json('invitation_token');

    $this->withHeaders($headers)->getJson('/api/invitations')
        ->assertOk()
        ->assertJsonPath('data.0.invitation_url', rtrim((string) config('app.frontend_url'), '/').'/invite/'.$token);

    $this->withHeaders($headers)->putJson("/api/invitations/{$invitationId}", ['role_id' => $secondRole->id])
        ->assertOk()
        ->assertJsonPath('data.role.id', $secondRole->id);

    $this->withHeaders($headers)->postJson("/api/invitations/{$invitationId}/resend")
        ->assertOk()
        ->assertJsonPath('data.email', 'pending@example.test');
    Mail::assertSent(CompanyInvitationMail::class, 2);

    $this->withHeaders($headers)->deleteJson("/api/invitations/{$invitationId}")->assertOk();
    $this->getJson("/api/auth/invitations/{$token}")->assertGone();
});

it('permite cambiar el rol y eliminar otro usuario sin eliminar al administrador actual', function (): void {
    [$company, $admin, $headers] = phaseTwoAdminContext('users-admin@example.test');
    $tenantContext = app(TenantContext::class);
    $role = $tenantContext->run((string) $company->id, fn () => Role::query()->create(['name' => 'Caja', 'active' => true]));
    $member = User::factory()->for($company)->create(['email' => 'managed-user@example.test']);

    $this->withHeaders($headers)->putJson("/api/users/{$member->id}/roles", ['roles' => [$role->id]])
        ->assertOk()
        ->assertJsonPath('data.roles.0.id', $role->id);

    $this->withHeaders($headers)->deleteJson("/api/users/{$admin->id}")->assertUnprocessable();
    $this->withHeaders($headers)->deleteJson("/api/users/{$member->id}")->assertOk();

    expect($member->fresh()->active)->toBeFalse();
});

it('rechaza invitaciones expiradas', function (): void {
    [$company, $user] = phaseTwoAdminContext('expiry-owner@example.test');
    $role = Role::withoutGlobalScopes()->where('name', 'Admin')->firstOrFail();
    $plain = Str::random(64);

    CompanyInvitation::withoutGlobalScopes()->create([
        'company_id' => $company->id,
        'role_id' => $role->id,
        'invited_by' => $user->id,
        'email' => 'expired@example.test',
        'token_hash' => hash('sha256', $plain),
        'expires_at' => now()->subMinute(),
    ]);

    $this->getJson("/api/auth/invitations/{$plain}")->assertStatus(410);
});

it('rota refresh tokens y revoca toda la familia al detectar reutilizacion', function (): void {
    $registered = $this->postJson('/api/auth/register', [
        'name' => 'Propietario',
        'email' => 'rotate@example.test',
        'password' => 'password-seguro',
        'company_name' => 'Rotacion SA',
        'company_ruc' => '1799999999010',
    ])->assertCreated();
    $first = $registered->json('refresh_token');

    $rotated = $this->postJson('/api/auth/refresh', ['refresh_token' => $first])->assertOk();
    $second = $rotated->json('refresh_token');
    expect($second)->not->toBe($first);

    $this->postJson('/api/auth/refresh', ['refresh_token' => $first])
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Se detecto reutilizacion del token; la sesion fue revocada.');
    $this->postJson('/api/auth/refresh', ['refresh_token' => $second])->assertUnauthorized();

    expect(DB::table('refresh_tokens')->where('revoked', false)->count())->toBe(0)
        ->and(DB::table('refresh_tokens')->whereNotNull('compromised_at')->count())->toBe(2);
});

it('limita fuerza bruta por cuenta e ip', function (): void {
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $this->postJson('/api/auth/login', [
            'email' => 'victim@example.test',
            'password' => 'incorrecta',
        ])->assertUnauthorized();
    }

    $this->postJson('/api/auth/login', [
        'email' => 'victim@example.test',
        'password' => 'incorrecta',
    ])->assertTooManyRequests();
});

/** @return array{Company, User, array<string, string>} */
function phaseTwoAdminContext(string $email): array
{
    $company = Company::factory()->create();
    $user = User::factory()->for($company)->create(['email' => $email]);
    $role = Role::withoutGlobalScopes()->firstOrCreate(
        ['company_id' => null, 'name' => 'Admin'],
        ['id' => (string) Str::uuid(), 'active' => true, 'is_system' => true],
    );
    $user->roles()->sync([$role->id]);

    return [$company, $user, ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)]];
}
