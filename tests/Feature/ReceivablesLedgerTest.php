<?php

use App\Models\Company;
use App\Models\Document;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PaymentTerm;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Tax;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    config()->set('receivables.timezone', 'America/Guayaquil');
    CarbonImmutable::setTestNow('2026-08-20 12:00:00 America/Guayaquil');
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('crea cuotas al emitir y conserva la suma exacta del documento', function (): void {
    $context = receivablesContext();
    $headers = receivablesHeaders($context['company']->id);

    $response = $this->withHeaders($headers)->postJson('/api/invoices', phaseThreeInvoicePayload($context, [
        'installments' => [
            ['due_date' => '2026-09-01', 'amount' => '30.00'],
            ['due_date' => '2026-10-01', 'amount' => '50.00'],
            ['due_date' => '2026-11-01', 'amount' => '20.00'],
        ],
    ]))->assertAccepted()
        ->assertJsonPath('data.total', 100)
        ->assertJsonPath('data.balance', 100)
        ->assertJsonPath('data.payment_status', 'unpaid')
        ->assertJsonCount(3, 'data.receivables');

    expect(collect($response->json('data.receivables'))->sum('amount'))->toBe(100)
        ->and($response->json('data.due_date'))->toBe('2026-11-01');
});

it('reconcilia cobros mixtos parciales y múltiples hasta saldo cero', function (): void {
    [$context, $invoice, $receivable, $headers] = issuedReceivable();

    $headers['Idempotency-Key'] = 'mixed-payment-batch-001';
    $first = $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'payment_date' => now()->toISOString(),
        'payments' => [
            ['method' => 'cash', 'amount' => '30.00'],
            ['method' => 'transfer', 'amount' => '50.00', 'reference' => 'TRX-50'],
        ],
        'allocations' => [['receivable_id' => $receivable->id, 'amount' => '80.00']],
    ])->assertCreated()->assertJsonCount(2, 'data');

    expect(collect($first->json('data'))->sum('amount'))->toBe(80)
        ->and((float) $receivable->fresh()->paid_amount)->toBe(80.0)
        ->and((float) $receivable->fresh()->balance)->toBe(20.0)
        ->and($invoice->fresh()->payment_status)->toBe('partial');

    $headers['Idempotency-Key'] = 'mixed-payment-batch-002';
    $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'card', 'amount' => '20.00']],
        'allocations' => [['receivable_id' => $receivable->id, 'amount' => '20.00']],
    ])->assertCreated();

    expect((float) $receivable->fresh()->balance)->toBe(0.0)
        ->and($receivable->fresh()->status)->toBe('paid')
        ->and((float) $invoice->fresh()->paid_amount)->toBe(100.0)
        ->and($invoice->fresh()->payment_status)->toBe('paid');
});

it('rechaza sobrepago implícito y permite anticipo que se aplica después', function (): void {
    [$context, $invoice, $receivable, $headers] = issuedReceivable();

    $headers['Idempotency-Key'] = 'overpayment-rejected-001';
    $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'transfer', 'amount' => '120.00']],
        'allocations' => [['receivable_id' => $receivable->id, 'amount' => '100.00']],
    ])->assertConflict();
    expect(Payment::query()->count())->toBe(0);

    $headers['Idempotency-Key'] = 'advance-payment-created-001';
    $advance = $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'payment_date' => now()->toISOString(),
        'allow_unapplied' => true,
        'payments' => [['method' => 'transfer', 'amount' => '120.00']],
        'allocations' => [],
    ])->assertCreated()
        ->assertJsonPath('data.0.unapplied_amount', 120);

    $paymentId = (string) $advance->json('data.0.id');
    $headers['Idempotency-Key'] = 'advance-payment-applied-001';
    $this->withHeaders($headers)->postJson("/api/payments/{$paymentId}/allocations", [
        'allocations' => [['receivable_id' => $receivable->id, 'amount' => '100.00']],
    ])->assertOk()->assertJsonPath('data.unapplied_amount', 20);

    expect($invoice->fresh()->payment_status)->toBe('paid')
        ->and((float) $invoice->fresh()->balance)->toBe(0.0);
});

it('no presenta un cobro directo de factura de contado como anticipo', function (): void {
    $context = receivablesContext();
    $headers = receivablesHeaders($context['company']->id);
    $invoice = phaseThreeDocument($context, '6.90', 'invoice', '001-001-000000002');
    $invoice->forceFill([
        'sale_condition' => 'cash',
        'paid_amount' => '6.90',
        'balance' => '0.00',
        'payment_status' => 'paid',
    ])->save();

    $payment = Payment::query()->create([
        'company_id' => $context['company']->id,
        'document_id' => $invoice->id,
        'partner_id' => $context['partner']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'inbound',
        'entry_type' => 'receipt',
        'method' => 'cash',
        'amount' => '6.90',
        'received_amount' => '10.00',
        'change_amount' => '3.10',
        'currency' => 'USD',
        'payment_date' => now(),
    ]);

    $this->withHeaders($headers)->getJson("/api/payments/{$payment->id}")
        ->assertOk()
        ->assertJsonPath('data.unapplied_amount', 0);

    $this->withHeaders($headers)->getJson('/api/receivables/aging?as_of=2026-08-20')
        ->assertOk()
        ->assertJsonPath('data.totals.unapplied_credits', 0)
        ->assertJsonCount(0, 'data.credits')
        ->assertJsonPath('data.customers.0.id', $context['partner']->id);
});

it('registra reverso inmutable e idempotente y restaura cartera', function (): void {
    [$context, $invoice, $receivable, $headers] = issuedReceivable();
    $headers['Idempotency-Key'] = 'payment-to-reverse-001';
    $payment = $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $context['partner']->id,
        'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'cash', 'amount' => '100.00']],
        'allocations' => [['receivable_id' => $receivable->id, 'amount' => '100.00']],
    ])->assertCreated();
    $paymentId = (string) $payment->json('data.0.id');

    $headers['Idempotency-Key'] = 'payment-reversal-001';
    $first = $this->withHeaders($headers)->postJson("/api/payments/{$paymentId}/reverse", [
        'reason' => 'Transferencia devuelta por el banco.',
    ])->assertCreated()->assertJsonPath('data.entry_type', 'reversal');
    $this->withHeaders($headers)->postJson("/api/payments/{$paymentId}/reverse", [
        'reason' => 'Transferencia devuelta por el banco.',
    ])->assertCreated()->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('data.id', $first->json('data.id'));

    $headers['Idempotency-Key'] = 'payment-reversal-again-001';
    $this->withHeaders($headers)->postJson("/api/payments/{$paymentId}/reverse", [
        'reason' => 'Segundo reverso inválido.',
    ])->assertConflict();

    expect(Payment::query()->where('entry_type', 'receipt')->count())->toBe(1)
        ->and(Payment::query()->where('entry_type', 'reversal')->count())->toBe(1)
        ->and((float) $receivable->fresh()->balance)->toBe(100.0)
        ->and($invoice->fresh()->payment_status)->toBe('unpaid');
});

it('clasifica aging con límite de hoy y excluye documentos sin cartera', function (): void {
    $context = receivablesContext();
    $headers = receivablesHeaders($context['company']->id);
    $asOf = '2026-08-20';

    foreach ([
        ['2026-08-20', '10.00'],
        ['2026-08-19', '20.00'],
        ['2026-07-11', '30.00'],
        ['2026-05-01', '40.00'],
    ] as $index => [$dueDate, $amount]) {
        $document = phaseThreeDocument($context, $amount, 'invoice', "INV-AGING-{$index}");
        Receivable::query()->create([
            'company_id' => $context['company']->id,
            'document_id' => $document->id,
            'partner_id' => $context['partner']->id,
            'installment_number' => 1,
            'due_date' => $dueDate,
            'amount' => $amount,
            'paid_amount' => 0,
            'balance' => $amount,
            'status' => 'open',
        ]);
    }
    phaseThreeDocument($context, '500.00', 'credit_note', 'NC-NO-AGING');

    $this->withHeaders($headers)->getJson("/api/receivables/aging?as_of={$asOf}")
        ->assertOk()
        ->assertJsonPath('data.totals.current', 10)
        ->assertJsonPath('data.totals.days_1_30', 20)
        ->assertJsonPath('data.totals.days_31_60', 30)
        ->assertJsonPath('data.totals.days_91_plus', 40)
        ->assertJsonPath('data.totals.outstanding', 100)
        ->assertJsonCount(4, 'data.receivables');
});

it('impide aplicar cartera o leer cobros de otra empresa', function (): void {
    [$first, , $firstReceivable, $headers] = issuedReceivable();
    JWTAuth::unsetToken();
    app('auth')->forgetGuards();
    [$second, , $secondReceivable, $secondHeaders] = issuedReceivable();

    $secondHeaders['Idempotency-Key'] = 'foreign-payment-created-001';
    $foreignPayment = $this->withHeaders($secondHeaders)->postJson('/api/payments', [
        'partner_id' => $second['partner']->id,
        'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'cash', 'amount' => '10.00']],
        'allocations' => [['receivable_id' => $secondReceivable->id, 'amount' => '10.00']],
    ])->assertCreated()->json('data.0.id');

    JWTAuth::unsetToken();
    app('auth')->forgetGuards();
    $headers['Idempotency-Key'] = 'foreign-payment-blocked-001';
    $this->withHeaders($headers)->postJson('/api/payments', [
        'partner_id' => $first['partner']->id,
        'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'cash', 'amount' => '10.00']],
        'allocations' => [['receivable_id' => $secondReceivable->id, 'amount' => '10.00']],
    ])->assertUnprocessable();
    $this->withHeaders($headers)->getJson("/api/payments/{$foreignPayment}")->assertNotFound();
    expect((float) $firstReceivable->fresh()->balance)->toBe(100.0);
});

function receivablesContext(): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa Cartera '.Str::random(5),
        'trade_name' => 'Cartera',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito',
        'environment' => 'test',
        'allow_credit_sales' => true,
        'active' => true,
    ]);
    $partner = Partner::query()->create([
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Cliente Cartera',
        'identification_type' => 'ruc',
        'identification' => '1790012345001',
        'active' => true,
    ]);
    $tax = Tax::query()->forceCreate([
        'company_id' => $company->id,
        'name' => 'IVA 0%',
        'percentage' => 0,
        'sri_code' => '0',
        'active' => true,
    ]);
    $product = Product::query()->forceCreate([
        'company_id' => $company->id,
        'name' => 'Servicio cartera',
        'sku' => 'CART-'.Str::upper(Str::random(6)),
        'type' => 'service',
        'tax_id' => $tax->id,
        'active' => true,
    ]);
    Sequence::query()->create([
        'company_id' => $company->id,
        'document_type' => 'invoice',
        'establishment' => '001',
        'emission_point' => '001',
        'current_number' => 0,
        'active' => true,
    ]);

    $paymentTerm = PaymentTerm::query()->create([
        'company_id' => $company->id,
        'name' => 'Credito 90 dias',
        'days' => 90,
        'active' => true,
    ]);

    return compact('company', 'partner', 'tax', 'product', 'paymentTerm');
}

function receivablesHeaders(string $companyId): array
{
    $user = User::query()->create([
        'company_id' => $companyId,
        'name' => 'Gestor de cartera',
        'email' => Str::lower(Str::random(10)).'@example.test',
        'password' => Hash::make('secret123'),
        'active' => true,
    ]);
    $permissions = collect([
        'documents.create', 'documents.read', 'documents.issue', 'documents.cancel',
        'payments.create', 'payments.read', 'payments.reverse', 'receivables.read',
    ])->map(fn (string $name) => Permission::query()->firstOrCreate(['name' => $name], [
        'description' => $name,
        'active' => true,
    ]));
    $role = Role::query()->create(['name' => 'Cartera '.Str::random(8), 'active' => true]);
    $role->permissions()->sync($permissions->pluck('id'));
    $user->roles()->sync([$role->id]);

    return [
        'Authorization' => 'Bearer '.JWTAuth::fromUser($user),
        'Idempotency-Key' => (string) Str::uuid(),
    ];
}

function phaseThreeInvoicePayload(array $context, array $overrides = []): array
{
    return array_merge([
        'partner_id' => $context['partner']->id,
        'currency' => 'USD',
        'issue_date' => '2026-08-20',
        'issue_now' => true,
        'sale_condition' => 'credit',
        'payment_term_id' => $context['paymentTerm']->id,
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Servicio de cartera',
            'quantity' => '1',
            'unit_price' => '100.00',
            'discount' => '0.00',
        ]],
    ], $overrides);
}

function issuedReceivable(): array
{
    $context = receivablesContext();
    $headers = receivablesHeaders($context['company']->id);
    $response = test()->withHeaders($headers)->postJson('/api/invoices', phaseThreeInvoicePayload($context))->assertAccepted();
    $invoice = Document::query()->findOrFail($response->json('data.id'));
    $receivable = Receivable::query()->where('document_id', $invoice->id)->firstOrFail();

    return [$context, $invoice, $receivable, $headers];
}

function phaseThreeDocument(array $context, string $total, string $type, string $number): Document
{
    return Document::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'type' => $type,
        'number' => $number,
        'issue_date' => '2026-01-01',
        'due_date' => '2026-01-01',
        'status' => 'authorized',
        'subtotal' => $total,
        'tax_total' => 0,
        'total' => $total,
        'paid_amount' => 0,
        'balance' => $total,
        'payment_status' => 'unpaid',
        'currency' => 'USD',
    ]);
}
