<?php

use App\Models\Category;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\ExpensePayment;
use App\Models\Inventory;
use App\Models\Partner;
use App\Models\Payable;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Receivable;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('calcula una verdad conocida con comparación COGS cobros obligaciones y zona horaria', function (): void {
    $context = reportingContext();
    $headers = reportingHeaders($context['company']->id, ['reports.view', 'dashboard.view']);

    reportingSale($context, '2026-08-09', 'invoice', '50.00', '57.50', '30.00', '1');
    $currentDocument = reportingSale($context, '2026-08-10', 'invoice', '100.00', '115.00', '60.00', '2');
    $secondDocument = reportingSale($context, '2026-08-15', 'invoice', '40.00', '46.00', '20.00', '1');
    reportingSale($context, '2026-08-16', 'credit_note', '20.00', '23.00', '12.00', '1');
    $firstReceivable = Receivable::query()->create([
        'company_id' => $context['company']->id,
        'document_id' => $currentDocument->id,
        'partner_id' => $context['customer']->id,
        'installment_number' => 1,
        'due_date' => '2026-08-14',
        'amount' => '115.00',
        'paid_amount' => '40.00',
        'balance' => '75.00',
        'status' => 'partial',
    ]);
    Receivable::query()->create([
        'company_id' => $context['company']->id,
        'document_id' => $secondDocument->id,
        'partner_id' => $context['customer']->id,
        'installment_number' => 1,
        'due_date' => '2026-09-15',
        'amount' => '46.00',
        'paid_amount' => '0.00',
        'balance' => '46.00',
        'status' => 'open',
    ]);
    $receipt = Payment::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['customer']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'inbound',
        'entry_type' => 'receipt',
        'method' => 'transfer',
        'amount' => '100.00',
        'currency' => 'USD',
        'payment_date' => '2026-08-10 23:30:00',
        'created_by' => $context['user']->id,
    ]);
    PaymentAllocation::query()->create([
        'company_id' => $context['company']->id,
        'payment_id' => $receipt->id,
        'receivable_id' => $firstReceivable->id,
        'amount' => '40.00',
        'entry_type' => 'application',
    ]);
    $reversedReceipt = Payment::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['customer']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'inbound',
        'entry_type' => 'receipt',
        'method' => 'cash',
        'amount' => '20.00',
        'currency' => 'USD',
        'payment_date' => '2026-08-12 12:00:00',
        'created_by' => $context['user']->id,
    ]);
    Payment::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['customer']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'inbound',
        'entry_type' => 'reversal',
        'method' => 'cash',
        'amount' => '20.00',
        'currency' => 'USD',
        'payment_date' => '2026-08-17 12:00:00',
        'created_by' => $context['user']->id,
        'reverses_payment_id' => $reversedReceipt->id,
    ]);

    Expense::query()->create([
        'company_id' => $context['company']->id,
        'expense_category_id' => $context['expenseCategory']->id,
        'partner_id' => $context['supplier']->id,
        'description' => 'Servicio de oficina',
        'expense_date' => '2026-08-12',
        'due_date' => '2026-08-13',
        'currency' => 'USD',
        'subtotal' => '30.00',
        'tax_total' => '0.00',
        'total' => '30.00',
        'paid_amount' => '0.00',
        'balance' => '30.00',
        'status' => 'overdue',
    ]);
    $expense = Expense::query()->latest('created_at')->firstOrFail();
    Payable::query()->create([
        'company_id' => $context['company']->id,
        'expense_id' => $expense->id,
        'partner_id' => $context['supplier']->id,
        'due_date' => '2026-08-13',
        'amount' => '30.00',
        'paid_amount' => '0.00',
        'credit_amount' => '0.00',
        'balance' => '30.00',
        'status' => 'overdue',
    ]);
    $purchase = Purchase::query()->create([
        'company_id' => $context['company']->id,
        'supplier_id' => $context['supplier']->id,
        'warehouse_id' => $context['warehouse']->id,
        'number' => 'COMP-001',
        'issue_date' => '2026-08-11',
        'due_date' => '2026-08-18',
        'currency' => 'USD',
        'status' => 'received',
        'subtotal' => '100.00',
        'discount_total' => '0.00',
        'tax_total' => '0.00',
        'total' => '100.00',
    ]);
    PurchaseItem::query()->create([
        'company_id' => $context['company']->id,
        'purchase_id' => $purchase->id,
        'product_id' => $context['product']->id,
        'warehouse_id' => $context['warehouse']->id,
        'line_number' => 1,
        'description' => 'Producto analítico',
        'quantity' => '5.0000',
        'unit_cost' => '20.000000',
        'discount' => '0.00',
        'tax_rate' => '0.0000',
        'subtotal' => '100.00',
        'tax_total' => '0.00',
        'total' => '100.00',
    ]);
    $purchasePayable = Payable::query()->create([
        'company_id' => $context['company']->id,
        'purchase_id' => $purchase->id,
        'partner_id' => $context['supplier']->id,
        'due_date' => '2026-08-18',
        'amount' => '100.00',
        'paid_amount' => '30.00',
        'credit_amount' => '0.00',
        'balance' => '70.00',
        'status' => 'partial',
    ]);
    $disbursement = Payment::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['supplier']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'outbound',
        'entry_type' => 'disbursement',
        'method' => 'transfer',
        'amount' => '30.00',
        'currency' => 'USD',
        'payment_date' => '2026-08-14 14:00:00',
        'created_by' => $context['user']->id,
    ]);
    PaymentAllocation::query()->create([
        'company_id' => $context['company']->id,
        'payment_id' => $disbursement->id,
        'payable_id' => $purchasePayable->id,
        'amount' => '30.00',
        'entry_type' => 'application',
    ]);
    Inventory::query()->create([
        'company_id' => $context['company']->id,
        'product_id' => $context['product']->id,
        'warehouse_id' => $context['warehouse']->id,
        'stock' => 2,
        'reserved_stock' => 0,
        'min_stock' => 5,
        'average_unit_cost' => '20.000000',
        'inventory_value' => '40.00',
    ]);

    $query = '?from=2026-08-10&to=2026-08-19&timezone=America%2FGuayaquil';
    $response = $this->withHeaders($headers)->getJson('/api/reports/analytics'.$query)->assertOk();

    $response
        ->assertJsonPath('data.meta.previous_period.from', '2026-07-31')
        ->assertJsonPath('data.meta.previous_period.to', '2026-08-09')
        ->assertJsonPath('data.summary.sales.value', 138)
        ->assertJsonPath('data.summary.sales.previous', 57.5)
        ->assertJsonPath('data.summary.collected.value', 100)
        ->assertJsonPath('data.summary.receivables.value', 121)
        ->assertJsonPath('data.summary.expenses.value', 30)
        ->assertJsonPath('data.summary.payables.value', 100)
        ->assertJsonPath('data.summary.gross_profit.value', 52)
        ->assertJsonPath('data.summary.net_revenue.value', 120)
        ->assertJsonPath('data.summary.cogs.value', 68)
        ->assertJsonPath('data.summary.operating_result.value', 22)
        ->assertJsonPath('data.summary.sales_count.value', 2)
        ->assertJsonPath('data.summary.average_ticket.value', 69)
        ->assertJsonPath('data.rankings.products.0.gross_profit', 52)
        ->assertJsonPath('data.rankings.products.0.unit_symbol', 'und')
        ->assertJsonPath('data.rankings.products.0.unit_dimension', 'count')
        ->assertJsonPath('data.rankings.suppliers.0.purchases', 100)
        ->assertJsonPath('data.rankings.suppliers.0.paid', 30)
        ->assertJsonPath('data.attention.low_stock.0.available_stock', '2.000000')
        ->assertJsonPath('data.attention.low_stock.0.unit_symbol', 'und')
        ->assertJsonPath('data.data_quality.profitability_is_estimate', true);

    $series = collect($response->json('data.series'))->keyBy('date');
    expect($series['2026-08-10']['collected'])->toBe(100)
        ->and($response->json('data.rankings.customers.0.overdue'))->toBe(75);

    $this->withHeaders($headers)->getJson('/api/dashboard'.$query)->assertOk()
        ->assertJsonPath('data.summary.sales.value', 138)
        ->assertJsonPath('data.chart_data.period.days', 7)
        ->assertJsonPath('data.chart_data.sales_by_category.0.revenue', 20)
        ->assertJsonPath('data.highlights.products.0.name', 'Producto analítico');
});

it('aísla tenants valida filtros y limita el período analítico', function (): void {
    $first = reportingContext();
    $second = reportingContext();
    reportingSale($second, '2026-08-10', 'invoice', '500.00', '575.00', '100.00', '1');
    $headers = reportingHeaders($first['company']->id, ['reports.view', 'dashboard.view']);

    $this->withHeaders($headers)->getJson('/api/reports/analytics?from=2026-08-10&to=2026-08-19')
        ->assertOk()->assertJsonPath('data.summary.sales.value', 0);
    $this->withHeaders($headers)->getJson('/api/reports/analytics?product_id='.$second['product']->id)
        ->assertUnprocessable();
    $this->withHeaders($headers)->getJson('/api/reports/analytics?from=2025-01-01&to=2026-08-19')
        ->assertUnprocessable();
});

it('desglosa impuestos precios históricos y cobros sin mezclar fechas ni duplicar reversos', function (): void {
    $context = reportingContext();
    $headers = reportingHeaders($context['company']->id, ['reports.view']);
    reportingSale($context, '2026-08-10', 'invoice', '100.00', '115.00', '60.00', '2');
    reportingSale($context, '2026-08-10', 'invoice', '40.00', '46.00', '20.00', '1');
    reportingSale($context, '2026-08-11', 'credit_note', '20.00', '23.00', '12.00', '1');
    foreach ([['cash', 'receipt', '50'], ['cash', 'reversal', '10'], ['transfer', 'receipt', '70']] as [$method, $entry, $amount]) {
        Payment::query()->create([
            'company_id' => $context['company']->id, 'partner_id' => $context['customer']->id,
            'batch_id' => (string) Str::uuid(), 'direction' => 'inbound', 'entry_type' => $entry,
            'method' => $method, 'amount' => $amount, 'currency' => 'USD',
            'payment_date' => '2026-08-10 15:00:00', 'created_by' => $context['user']->id,
        ]);
    }
    $query = http_build_query([
        'from' => '2026-08-10', 'to' => '2026-08-11', 'timezone' => 'America/Guayaquil',
        'product_id' => $context['product']->id, 'customer_id' => $context['customer']->id,
        'user_id' => $context['user']->id, 'payment_method' => 'cash',
    ]);
    $this->withHeaders($headers)->getJson('/api/reports/analytics?'.$query)->assertOk()
        ->assertJsonPath('data.summary.tax.value', 18)
        ->assertJsonPath('data.summary.returns.value', 23)
        ->assertJsonPath('data.summary.collected.value', 40)
        ->assertJsonPath('data.details.taxes.0.base', 120)
        ->assertJsonPath('data.details.product_history.0.units', 3)
        ->assertJsonPath('data.details.product_history.0.price', 46.666667)
        ->assertJsonPath('data.details.product_history.0.unit_cost', 26.666667)
        ->assertJsonCount(1, 'data.details.customer_payments')
        ->assertJsonPath('data.details.customer_payments.0.amount', 40);
});

it('compara períodos de calendario y muestra ventas POS pendientes de autorización sin incluir suspendidas', function (): void {
    $context = reportingContext();
    $headers = reportingHeaders($context['company']->id, ['reports.view', 'dashboard.view']);
    $sale = reportingSale($context, '2026-08-10', 'invoice', '100.00', '115.00', '60.00', '2');
    $sale->forceFill(['is_pos' => true, 'pos_status' => 'completed', 'status' => 'issued'])->save();
    $suspended = reportingSale($context, '2026-08-10', 'invoice', '900.00', '1035.00', '60.00', '2');
    $suspended->forceFill(['is_pos' => true, 'pos_status' => 'suspended', 'status' => 'draft'])->save();
    $this->withHeaders($headers)->getJson('/api/dashboard?from=2026-08-10&to=2026-08-10&timezone=America/Guayaquil')
        ->assertOk()->assertJsonPath('data.operation.sales.value', 115)
        ->assertJsonPath('data.operation.count.value', 1)
        ->assertJsonPath('data.summary.sales.value', 0)
        ->assertJsonPath('data.operation.products.0.amount', 100);
    $this->withHeaders($headers)->getJson('/api/reports/analytics?from=2026-08-01&to=2026-08-10&comparison=month')
        ->assertOk()->assertJsonPath('data.meta.previous_period.from', '2026-07-01')
        ->assertJsonPath('data.meta.previous_period.to', '2026-07-10');
    $this->withHeaders($headers)->getJson('/api/reports/analytics?comparison=invalid')->assertUnprocessable();
});

it('filters every reporting projection by the user who issued sales or registered expense payments', function (): void {
    $context = reportingContext();
    $headers = reportingHeaders($context['company']->id, ['reports.view']);
    reportingSale($context, '2026-08-10', 'invoice', '100.00', '115.00', '60.00', '2');
    $expense = Expense::query()->create([
        'company_id' => $context['company']->id,
        'expense_category_id' => $context['expenseCategory']->id,
        'partner_id' => $context['supplier']->id,
        'description' => 'Gasto registrado por el usuario',
        'expense_date' => '2026-08-10',
        'currency' => 'USD',
        'subtotal' => '30.00',
        'tax_total' => '0.00',
        'total' => '30.00',
        'paid_amount' => '30.00',
        'balance' => '0.00',
        'status' => 'paid',
    ]);
    ExpensePayment::query()->create([
        'company_id' => $context['company']->id,
        'expense_id' => $expense->id,
        'amount' => '30.00',
        'paid_at' => '2026-08-10 10:00:00',
        'method' => 'cash',
        'created_by' => $context['user']->id,
    ]);

    $this->withHeaders($headers)
        ->getJson('/api/reports/analytics?from=2026-08-10&to=2026-08-10&user_id='.$context['user']->id)
        ->assertOk()
        ->assertJsonPath('data.summary.sales.value', 115)
        ->assertJsonPath('data.summary.expenses.value', 30)
        ->assertJsonPath('data.rankings.sales_by_user.0.id', $context['user']->id)
        ->assertJsonPath('data.rankings.expense_categories.0.amount', 30);
});

it('exports the filtered report as PDF and Excel with the export permission', function (): void {
    $context = reportingContext();
    $headers = reportingHeaders($context['company']->id, ['reports.view', 'reports.export']);
    reportingSale($context, '2026-08-10', 'invoice', '100.00', '115.00', '60.00', '2');

    $this->withHeaders($headers)
        ->get('/api/reports/analytics/export/pdf?view=products&from=2026-08-01&to=2026-08-31')
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf')
        ->assertHeader('content-disposition', 'attachment; filename="reporte-products-2026-08-01-2026-08-31.pdf"');

    $this->withHeaders($headers)
        ->get('/api/reports/analytics/export/xlsx?view=products&from=2026-08-01&to=2026-08-31')
        ->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->assertHeader('content-disposition', 'attachment; filename="reporte-products-2026-08-01-2026-08-31.xlsx"');
});

function reportingContext(): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa Analytics '.Str::random(5),
        'trade_name' => 'Analytics',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito',
        'environment' => 'test',
        'active' => true,
    ]);
    $user = User::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Analista',
        'email' => Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'),
        'active' => true,
    ]);
    $category = Category::query()->forceCreate(['company_id' => $company->id, 'name' => 'Tecnología', 'active' => true]);
    $product = Product::query()->forceCreate([
        'company_id' => $company->id,
        'name' => 'Producto analítico',
        'sku' => 'AN-'.Str::upper(Str::random(5)),
        'category_id' => $category->id,
        'type' => 'product',
        'active' => true,
    ]);
    $warehouse = Warehouse::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Principal',
        'active' => true,
    ]);
    $customer = Partner::query()->create([
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Cliente Analytics',
        'identification_type' => 'ruc',
        'identification' => '099'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'active' => true,
    ]);
    $customer->roles()->create(['company_id' => $company->id, 'role' => 'customer', 'active' => true]);
    $supplier = Partner::query()->create([
        'company_id' => $company->id,
        'type' => 'supplier',
        'name' => 'Proveedor Analytics',
        'identification_type' => 'ruc',
        'identification' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'active' => true,
    ]);
    $supplier->roles()->create(['company_id' => $company->id, 'role' => 'supplier', 'active' => true]);
    $expenseCategory = ExpenseCategory::query()->create(['company_id' => $company->id, 'name' => 'Administración', 'active' => true]);

    return compact('company', 'user', 'category', 'product', 'warehouse', 'customer', 'supplier', 'expenseCategory');
}

function reportingSale(array $context, string $date, string $type, string $subtotal, string $total, string $cogs, string $quantity): Document
{
    $document = Document::query()->create([
        'company_id' => $context['company']->id,
        'type' => $type,
        'number' => strtoupper(substr($type, 0, 2)).'-'.Str::upper(Str::random(8)),
        'partner_id' => $context['customer']->id,
        'issue_date' => $date,
        'status' => 'authorized',
        'subtotal' => $subtotal,
        'tax_total' => (string) ((float) $total - (float) $subtotal),
        'total' => $total,
        'currency' => 'USD',
        'issued_by' => $context['user']->id,
        'issued_at' => $date.' 12:00:00',
    ]);
    DocumentItem::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'company_id' => $context['company']->id,
        'document_id' => $document->id,
        'product_id' => $context['product']->id,
        'description' => 'Producto analítico',
        'quantity' => $quantity,
        'unit_price' => (string) ((float) $subtotal / (float) $quantity),
        'discount' => '0.00',
        'subtotal' => $subtotal,
        'tax_rate' => '15.0000',
        'tax_amount' => (string) ((float) $total - (float) $subtotal),
        'total' => $total,
        'unit_cost_snapshot' => (string) ((float) $cogs / (float) $quantity),
        'cost_total_snapshot' => $cogs,
        'cost_snapshot_source' => 'weighted_average',
        'cost_snapshot_estimated' => false,
        'cost_snapshot_at' => $date.' 12:00:00',
    ]);

    return $document;
}

function reportingHeaders(string $companyId, array $permissionNames): array
{
    $user = User::query()->where('company_id', $companyId)->firstOrFail();
    $permissions = collect($permissionNames)->map(fn (string $name) => Permission::query()->firstOrCreate(
        ['name' => $name],
        ['id' => (string) Str::uuid(), 'description' => $name, 'active' => true],
    ));
    $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Analytics '.Str::random(6), 'active' => true]);
    $role->permissions()->sync($permissions->pluck('id'));
    $user->roles()->sync([$role->id]);

    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}
