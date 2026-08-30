<?php

use App\Jobs\GenerateRecurringExpenses;
use App\Models\Company;
use App\Models\CostCenter;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpenseRecurrence;
use App\Models\Partner;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('reconcilia gasto parcial pagado reversado y resumen por categoria', function (): void {
    $context = expenseContext();
    $headers = expenseAuthHeaders($context['company']->id);
    $headers['Idempotency-Key'] = 'expense-create-ledger-001';

    $created = $this->withHeaders($headers)->postJson('/api/expenses', [
        'expense_category_id' => $context['category']->id,
        'partner_id' => $context['partner']->id,
        'cost_center_id' => $context['costCenter']->id,
        'description' => 'Internet oficina',
        'expense_date' => today()->toDateString(),
        'due_date' => today()->addDays(5)->toDateString(),
        'subtotal' => '100.00',
        'tax_total' => '15.00',
        'paid_amount' => '40.00',
        'paid_at' => now()->toISOString(),
        'payment_method' => 'transfer',
    ])->assertCreated()
        ->assertJsonPath('data.total', 115)
        ->assertJsonPath('data.paid_amount', 40)
        ->assertJsonPath('data.balance', 75)
        ->assertJsonPath('data.status', 'partial');

    $expenseId = (string) $created->json('data.id');
    $headers['Idempotency-Key'] = 'expense-pay-ledger-001';
    $paid = $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/payments", [
        'amount' => '75.00',
        'paid_at' => now()->toISOString(),
        'method' => 'card',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.balance', 0);

    $paymentId = collect($paid->json('data.payments'))->firstWhere('amount', 75)['id'];
    $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/payments/{$paymentId}/reverse", [
        'reason' => 'Pago duplicado por el banco.',
    ])->assertOk()
        ->assertJsonPath('data.status', 'partial')
        ->assertJsonPath('data.balance', 75);

    $this->withHeaders($headers)->getJson('/api/expenses/summary?group_by=category')
        ->assertOk()
        ->assertJsonPath('data.0.label', 'Servicios')
        ->assertJsonPath('data.0.accrued', 115)
        ->assertJsonPath('data.0.paid', 40)
        ->assertJsonPath('data.0.balance', 75)
        ->assertJsonPath('totals.accrued', 115)
        ->assertJsonPath('totals.paid', 40)
        ->assertJsonPath('totals.balance', 75)
        ->assertJsonPath('totals.overdue', 0);

    $this->withHeaders($headers)->getJson('/api/expenses/summary?group_by=supplier')
        ->assertOk()
        ->assertJsonPath('data.0.label', 'Proveedor Demo');

    $this->withHeaders($headers)->getJson('/api/expenses/summary?group_by=period')
        ->assertOk()
        ->assertJsonPath('data.0.label', today()->format('Y-m'));
});

it('calcula pendiente vencido y exige reversar pagos antes de anular', function (): void {
    $context = expenseContext();
    $headers = expenseAuthHeaders($context['company']->id);

    $headers['Idempotency-Key'] = 'expense-overdue-create-001';
    $overdue = $this->withHeaders($headers)->postJson('/api/expenses', expensePayload($context, [
        'description' => 'Arriendo vencido',
        'expense_date' => today()->subDays(10)->toDateString(),
        'due_date' => today()->subDay()->toDateString(),
    ]))->assertCreated()->assertJsonPath('data.status', 'overdue');

    $headers['Idempotency-Key'] = 'expense-pending-create-001';
    $pending = $this->withHeaders($headers)->postJson('/api/expenses', expensePayload($context, [
        'description' => 'Arriendo siguiente',
        'due_date' => today()->addDays(10)->toDateString(),
    ]))->assertCreated()->assertJsonPath('data.status', 'pending');

    $expenseId = (string) $pending->json('data.id');
    $headers['Idempotency-Key'] = 'expense-cancel-pay-001';
    $payment = $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/payments", [
        'amount' => '10.00',
        'paid_at' => now()->toISOString(),
        'method' => 'cash',
    ])->assertCreated();

    $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/cancel", [
        'reason' => 'Registro ingresado por error.',
    ])->assertConflict();

    $paymentId = $payment->json('data.payments.0.id');
    $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/payments/{$paymentId}/reverse", [
        'reason' => 'Corrección previa a anulación.',
    ])->assertOk();

    $this->withHeaders($headers)->postJson("/api/expenses/{$expenseId}/cancel", [
        'reason' => 'Registro ingresado por error.',
    ])->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect($overdue->json('data.id'))->not->toBe($expenseId);
});

it('mantiene adjuntos privados y aislados por empresa', function (): void {
    Storage::fake('local');
    $first = expenseContext();
    $second = expenseContext();
    $firstHeaders = expenseAuthHeaders($first['company']->id);
    $firstHeaders['Idempotency-Key'] = 'expense-attachment-create-001';
    $expenseId = $this->withHeaders($firstHeaders)
        ->postJson('/api/expenses', expensePayload($first))
        ->assertCreated()
        ->json('data.id');

    $uploaded = $this->withHeaders($firstHeaders)->post("/api/expenses/{$expenseId}/attachments", [
        'file' => UploadedFile::fake()->create('factura-proveedor.pdf', 30, 'application/pdf'),
    ])->assertCreated();
    $attachmentId = $uploaded->json('data.id');

    $this->withHeaders($firstHeaders)->post("/api/expenses/{$expenseId}/attachments", [
        'file' => UploadedFile::fake()->create('factura-proveedor.pdf', 30, 'application/pdf'),
    ])->assertOk()
        ->assertJsonPath('data.id', $attachmentId)
        ->assertJsonPath('duplicate', true);

    $this->withHeaders($firstHeaders)
        ->get("/api/expenses/{$expenseId}/attachments/{$attachmentId}")
        ->assertOk()
        ->assertHeader('cache-control', 'no-store, private');

    JWTAuth::unsetToken();
    app('auth')->forgetGuards();
    $secondHeaders = expenseAuthHeaders($second['company']->id);
    $this->withHeaders($secondHeaders)
        ->get("/api/expenses/{$expenseId}/attachments/{$attachmentId}")
        ->assertNotFound();

    expect(Storage::disk('local')->allFiles())->toHaveCount(1);
});

it('genera recurrencias una sola vez y respeta su cancelacion', function (): void {
    $context = expenseContext();
    $recurrence = ExpenseRecurrence::query()->create([
        'company_id' => $context['company']->id,
        'expense_category_id' => $context['category']->id,
        'partner_id' => $context['partner']->id,
        'cost_center_id' => $context['costCenter']->id,
        'description' => 'Suscripción mensual',
        'frequency' => 'monthly',
        'interval' => 1,
        'due_days' => 5,
        'next_run_date' => today()->toDateString(),
        'currency' => 'USD',
        'subtotal' => '20.00',
        'tax_total' => '3.00',
        'total' => '23.00',
        'active' => true,
    ]);

    $job = new GenerateRecurringExpenses;
    $job->handle(app(TenantContext::class));
    $job->handle(app(TenantContext::class));

    expect(Expense::query()->where('recurrence_id', $recurrence->id)->count())->toBe(1)
        ->and($recurrence->fresh()->generated_count)->toBe(1);

    $headers = expenseAuthHeaders($context['company']->id);
    $this->withHeaders($headers)
        ->postJson("/api/expense-recurrences/{$recurrence->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.active', false);

    $recurrence->forceFill(['next_run_date' => today(), 'active' => false])->save();
    $job->handle(app(TenantContext::class));
    expect(Expense::query()->where('recurrence_id', $recurrence->id)->count())->toBe(1);
});

it('rechaza asociaciones y lecturas entre empresas', function (): void {
    $first = expenseContext();
    $second = expenseContext();
    $headers = expenseAuthHeaders($first['company']->id);
    $headers['Idempotency-Key'] = 'expense-cross-tenant-001';

    $this->withHeaders($headers)->postJson('/api/expenses', expensePayload($first, [
        'expense_category_id' => $second['category']->id,
    ]))->assertUnprocessable()->assertJsonStructure(['error' => ['expense_category_id']]);

    $foreign = Expense::query()->create([
        'company_id' => $second['company']->id,
        'expense_category_id' => $second['category']->id,
        'description' => 'Privado',
        'expense_date' => today(),
        'currency' => 'USD',
        'subtotal' => 1,
        'tax_total' => 0,
        'total' => 1,
        'paid_amount' => 0,
        'balance' => 1,
        'status' => 'pending',
    ]);
    $this->withHeaders($headers)->getJson("/api/expenses/{$foreign->id}")->assertNotFound();
});

function expenseContext(): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa Gastos '.Str::random(4),
        'trade_name' => 'Gastos',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito',
        'environment' => 'test',
        'active' => true,
    ]);
    $category = ExpenseCategory::query()->create([
        'company_id' => $company->id,
        'name' => 'Servicios',
        'active' => true,
    ]);
    $partner = Partner::query()->create([
        'company_id' => $company->id,
        'type' => 'supplier',
        'name' => 'Proveedor Demo',
        'identification_type' => 'ruc',
        'identification' => '1790012345001',
        'active' => true,
    ]);
    $costCenter = CostCenter::query()->create([
        'company_id' => $company->id,
        'code' => 'ADM',
        'name' => 'Administración',
        'active' => true,
    ]);

    return compact('company', 'category', 'partner', 'costCenter');
}

function expensePayload(array $context, array $overrides = []): array
{
    return array_merge([
        'expense_category_id' => $context['category']->id,
        'partner_id' => $context['partner']->id,
        'cost_center_id' => $context['costCenter']->id,
        'description' => 'Gasto operativo',
        'expense_date' => today()->toDateString(),
        'due_date' => today()->addDays(5)->toDateString(),
        'subtotal' => '50.00',
        'tax_total' => '7.50',
    ], $overrides);
}

function expenseAuthHeaders(string $companyId): array
{
    $user = User::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $companyId,
        'name' => 'Contador Gastos',
        'email' => Str::lower(Str::random(10)).'@example.test',
        'password' => Hash::make('secret123'),
        'active' => true,
    ]);
    $permissions = collect(['expenses.create', 'expenses.read', 'expenses.update', 'expenses.pay', 'expenses.cancel', 'expenses.attach'])
        ->map(fn (string $name) => Permission::query()->firstOrCreate(['name' => $name], [
            'id' => (string) Str::uuid(),
            'description' => $name,
            'active' => true,
        ]));
    $role = Role::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Contador '.Str::random(8),
        'active' => true,
    ]);
    $role->permissions()->sync($permissions->pluck('id'));
    $user->roles()->sync([$role->id]);

    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}
