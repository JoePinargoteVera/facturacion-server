<?php

use App\Models\Company;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\Partner;
use App\Models\Payable;
use App\Models\Payment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\Tax;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PayableService;
use App\Services\InventoryCostingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('asocia el producto al proveedor al guardar la compra', function (): void {
    $context = procurementContext();
    $supplier = procurementSupplier($context['company']->id);
    $headers = procurementHeaders($context['company']->id);

    $this->withHeaders($headers)->postJson('/api/purchases', purchasePayload($context, $supplier))->assertCreated();

    expect(DB::table('product_partner')->where('company_id', $context['company']->id)
        ->where('product_id', $context['product']->id)->where('partner_id', $supplier->id)->count())->toBe(1);
    $this->withHeaders($headers)->getJson('/api/products')->assertOk()
        ->assertJsonPath('data.data.0.supplier_ids.0', $supplier->id);
});

it('descuenta lotes por vencimiento y conserva la trazabilidad del movimiento', function (): void {
    $context = procurementContext();
    $product = $context['product'];
    $product->forceFill(['track_batches' => true, 'track_expiration' => true])->save();
    $inventory = app(InventoryCostingService::class);

    $inventory->receive($product, '2', '5', $context['warehouse']->id, [
        'batch' => 'L-A', 'expires_on' => today()->addDays(10)->toDateString(),
    ]);
    $inventory->receive($product, '3', '5', $context['warehouse']->id, [
        'batch' => 'L-B', 'expires_on' => today()->addDays(30)->toDateString(),
    ]);
    $issued = $inventory->issue($product, '4', $context['warehouse']->id);

    expect($issued['lots'])->toHaveCount(2)
        ->and($issued['lots'][0]['batch'])->toBe('L-A')
        ->and((float) $issued['lots'][0]['quantity'])->toBe(2.0)
        ->and((float) DB::table('inventory_lots')->where('batch_code', 'L-A')->value('quantity'))->toBe(0.0)
        ->and((float) DB::table('inventory_lots')->where('batch_code', 'L-B')->value('quantity'))->toBe(1.0)
        ->and(DB::table('inventory_lot_movements')->where('inventory_movement_id', $issued['movement']->id)->count())->toBe(2);
});

it('mantiene un partner con roles simultaneos y filtros sin duplicarlo', function (): void {
    $context = procurementContext();
    $headers = procurementHeaders($context['company']->id);

    $created = $this->withHeaders($headers)->postJson('/api/partners', [
        'name' => 'Comercial Mixto',
        'identification_type' => 'ruc',
        'identification' => '1799988877001',
        'roles' => ['customer', 'supplier'],
    ])->assertCreated()->assertJsonPath('data.type', 'customer')->assertJsonCount(2, 'data.roles');

    $id = (string) $created->json('data.id');
    $this->withHeaders($headers)->getJson('/api/partners?role=supplier')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
    $this->withHeaders($headers)->getJson('/api/partners?role=customer')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

    expect(Partner::query()->where('identification', '1799988877001')->count())->toBe(1)
        ->and(Partner::query()->findOrFail($id)->roles()->count())->toBe(2);
});

it('crea un proveedor desde compras y normaliza el tipo de identificacion omitido', function (): void {
    $context = procurementContext();
    $headers = procurementHeaders($context['company']->id);

    $this->withHeaders($headers)->postJson('/api/partners', [
        'name' => 'Proveedor rápido',
        'identification' => '1791321596001',
        'roles' => ['supplier'],
    ])->assertCreated()->assertJsonPath('data.identification_type', 'ci');

    $this->withHeaders($headers)->postJson('/api/partners', [
        'name' => 'Proveedor siguiente',
        'identification_type' => 'ruc',
        'identification' => '1791321596002',
        'roles' => ['supplier'],
    ])->assertCreated();
    $this->withHeaders($headers)->getJson('/api/partners?role=supplier&limit=1&page=2')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Proveedor siguiente');
});

it('expone el inventario real filtrado y aislado por empresa', function (): void {
    $context = procurementContext();
    $foreign = procurementContext();
    $headers = procurementHeaders($context['company']->id);

    Inventory::query()->create([
        'company_id' => $context['company']->id,
        'product_id' => $context['product']->id,
        'warehouse_id' => $context['warehouse']->id,
        'stock' => 7,
        'reserved_stock' => 2,
        'min_stock' => 6,
        'average_unit_cost' => 4.5,
        'inventory_value' => 31.5,
        'cost_is_estimated' => false,
    ]);
    Inventory::query()->create([
        'company_id' => $foreign['company']->id,
        'product_id' => $foreign['product']->id,
        'warehouse_id' => $foreign['warehouse']->id,
        'stock' => 99,
        'reserved_stock' => 0,
        'min_stock' => 0,
        'average_unit_cost' => 1,
        'inventory_value' => 99,
        'cost_is_estimated' => false,
    ]);

    $this->withHeaders($headers)
        ->getJson('/api/inventory?status=low&per_page=10')
        ->assertOk()
        ->assertJsonCount(1, 'data.rows')
        ->assertJsonPath('data.rows.0.product_id', $context['product']->id)
        ->assertJsonPath('data.rows.0.available_stock', '5.000000')
        ->assertJsonPath('data.rows.0.status', 'low')
        ->assertJsonPath('data.summary.stock', '7')
        ->assertJsonPath('data.summary.inventory_value', '31.5')
        ->assertJsonCount(1, 'data.warehouses')
        ->assertJsonPath('data.pagination.total', 1);
});

it('recibe compra una vez calcula impuestos costo promedio payable pago reverso y devolucion', function (): void {
    Storage::fake('local');
    $context = procurementContext();
    $headers = procurementHeaders($context['company']->id);
    $supplier = procurementSupplier($context['company']->id);

    $headers['Idempotency-Key'] = 'purchase-create-001';
    $payload = purchasePayload($context, $supplier);
    $created = $this->withHeaders($headers)->postJson('/api/purchases', $payload)->assertCreated()
        ->assertJsonPath('data.subtotal', 90)
        ->assertJsonPath('data.discount_total', 10)
        ->assertJsonPath('data.tax_total', 13.5)
        ->assertJsonPath('data.total', 103.5)
        ->assertJsonPath('data.status', 'draft');
    $purchaseId = (string) $created->json('data.id');
    $itemId = (string) $created->json('data.items.0.id');

    $headers['Idempotency-Key'] = 'purchase-duplicate-001';
    $this->withHeaders($headers)->postJson('/api/purchases', $payload)->assertConflict();
    $attachment = $this->withHeaders($headers)->post("/api/purchases/{$purchaseId}/attachments", [
        'file' => UploadedFile::fake()->create('factura-proveedor.pdf', 120, 'application/pdf'),
    ])->assertCreated();
    $this->withHeaders($headers)->get("/api/purchases/{$purchaseId}/attachments/".$attachment->json('data.id'))
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    $headers['Idempotency-Key'] = 'purchase-receive-001';
    $this->withHeaders($headers)->postJson("/api/purchases/{$purchaseId}/receive", [])->assertOk()
        ->assertJsonPath('data.status', 'received')->assertJsonPath('data.payable.balance', 103.5);
    $this->withHeaders($headers)->postJson("/api/purchases/{$purchaseId}/receive", [])->assertOk()
        ->assertHeader('Idempotency-Replayed', 'true');

    $inventory = Inventory::query()->where('product_id', $context['product']->id)->where('warehouse_id', $context['warehouse']->id)->firstOrFail();
    $payable = Payable::query()->where('purchase_id', $purchaseId)->firstOrFail();
    expect((int) $inventory->stock)->toBe(10)
        ->and((float) $inventory->average_unit_cost)->toBe(10.0)
        ->and(Payable::query()->where('purchase_id', $purchaseId)->count())->toBe(1);

    $headers['Idempotency-Key'] = 'purchase-payment-001';
    $payment = $this->withHeaders($headers)->postJson('/api/outgoing-payments', [
        'partner_id' => $supplier->id, 'currency' => 'USD', 'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'transfer', 'amount' => '40.00', 'reference' => 'TR-40']],
        'allocations' => [['payable_id' => $payable->id, 'amount' => '40.00']],
    ])->assertCreated()->assertJsonPath('data.0.direction', 'outbound');
    $paymentId = (string) $payment->json('data.0.id');
    expect((float) $payable->fresh()->balance)->toBe(63.5);

    $headers['Idempotency-Key'] = 'purchase-advance-001';
    $advance = $this->withHeaders($headers)->postJson('/api/outgoing-payments', [
        'partner_id' => $supplier->id, 'currency' => 'USD', 'payment_date' => now()->toISOString(),
        'allow_unapplied' => true,
        'payments' => [['method' => 'cash', 'amount' => '70.00']], 'allocations' => [],
    ])->assertCreated()->assertJsonPath('data.0.unapplied_amount', 70);
    $headers['Idempotency-Key'] = 'purchase-advance-allocate-001';
    $this->withHeaders($headers)->postJson('/api/outgoing-payments/'.$advance->json('data.0.id').'/allocations', [
        'allocations' => [['payable_id' => $payable->id, 'amount' => '63.50']],
    ])->assertOk()->assertJsonPath('data.unapplied_amount', 6.5);
    expect($payable->fresh()->status)->toBe('paid');

    $headers['Idempotency-Key'] = 'purchase-payment-reverse-001';
    $this->withHeaders($headers)->postJson("/api/outgoing-payments/{$paymentId}/reverse", [
        'reason' => 'Transferencia rechazada por el banco.',
    ])->assertCreated();
    expect((float) $payable->fresh()->balance)->toBe(40.0);

    $headers['Idempotency-Key'] = 'purchase-return-001';
    $this->withHeaders($headers)->postJson("/api/purchases/{$purchaseId}/returns", [
        'number' => 'DEV-001', 'return_date' => today()->toDateString(),
        'reason' => 'Mercadería con defecto de fábrica.',
        'items' => [['purchase_item_id' => $itemId, 'quantity' => '2']],
    ])->assertCreated()->assertJsonPath('data.status', 'partially_returned')
        ->assertJsonPath('data.payable.credit_amount', 20.7);

    expect((int) $inventory->fresh()->stock)->toBe(8)
        ->and((float) $payable->fresh()->balance)->toBe(19.3)
        ->and(Payment::query()->where('direction', 'outbound')->count())->toBe(3);

    $this->withHeaders($headers)->getJson('/api/payables/aging')->assertOk()
        ->assertJsonPath('data.totals.outstanding', 19.3)
        ->assertJsonPath('data.payables.0.source', 'purchase');
});

it('reconcilia un gasto con proveedor desde el libro comun de pagos salientes', function (): void {
    $context = procurementContext();
    $headers = procurementHeaders($context['company']->id);
    $supplier = procurementSupplier($context['company']->id);
    $category = ExpenseCategory::query()->create(['company_id' => $context['company']->id, 'name' => 'Operación', 'active' => true]);
    $expense = Expense::query()->create([
        'company_id' => $context['company']->id, 'expense_category_id' => $category->id,
        'partner_id' => $supplier->id, 'description' => 'Servicio técnico',
        'expense_date' => today(), 'due_date' => today()->addDays(5), 'currency' => 'USD',
        'subtotal' => 100, 'tax_total' => 0, 'total' => 100, 'paid_amount' => 0,
        'balance' => 100, 'status' => 'pending',
    ]);
    $payable = app(PayableService::class)->syncExpense($expense);

    $headers['Idempotency-Key'] = 'expense-outgoing-001';
    $payment = $this->withHeaders($headers)->postJson('/api/outgoing-payments', [
        'partner_id' => $supplier->id, 'payment_date' => now()->toISOString(),
        'payments' => [['method' => 'card', 'amount' => '60.00']],
        'allocations' => [['payable_id' => $payable->id, 'amount' => '60.00']],
    ])->assertCreated();
    expect((float) $expense->fresh()->paid_amount)->toBe(60.0)
        ->and((float) $expense->fresh()->balance)->toBe(40.0)
        ->and($expense->fresh()->status)->toBe('partial');

    $headers['Idempotency-Key'] = 'expense-outgoing-reverse-001';
    $this->withHeaders($headers)->postJson('/api/outgoing-payments/'.$payment->json('data.0.id').'/reverse', [
        'reason' => 'Pago saliente duplicado.',
    ])->assertCreated();
    expect((float) $expense->fresh()->paid_amount)->toBe(0.0)
        ->and((float) $payable->fresh()->balance)->toBe(100.0);
});

it('rechaza proveedor y compra pertenecientes a otra empresa', function (): void {
    $first = procurementContext();
    $second = procurementContext();
    $foreignSupplier = procurementSupplier($second['company']->id);
    $headers = procurementHeaders($first['company']->id);
    $headers['Idempotency-Key'] = 'cross-tenant-purchase-001';
    $this->withHeaders($headers)->postJson('/api/purchases', purchasePayload($first, $foreignSupplier))->assertUnprocessable();
});

it('rechaza un proveedor inactivo aunque conserve el rol de proveedor', function (): void {
    $context = procurementContext();
    $supplier = procurementSupplier($context['company']->id);
    $supplier->update(['active' => false]);

    $headers = procurementHeaders($context['company']->id);
    $headers['Idempotency-Key'] = 'inactive-supplier-purchase-001';

    $this->withHeaders($headers)
        ->postJson('/api/purchases', purchasePayload($context, $supplier))
        ->assertUnprocessable();
});

it('acepta costos decimales y gobierna cantidades fraccionarias por producto', function (): void {
    $context = procurementContext();
    $supplier = procurementSupplier($context['company']->id);
    $headers = procurementHeaders($context['company']->id);
    $payload = purchasePayload($context, $supplier);
    $payload['items'][0]['quantity'] = 2;
    $payload['items'][0]['unit_cost'] = '1.234567';
    $payload['items'][0]['discount'] = '0.00';

    $this->withHeaders($headers)
        ->postJson('/api/purchases', $payload)
        ->assertCreated()
        ->assertJsonPath('data.total', 2.84);

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload['number'] = 'FAC-FRACCIONARIA';
    $payload['items'][0]['quantity'] = '1.5';

    $response = $this->withHeaders($headers)
        ->postJson('/api/purchases', $payload)
        ->assertConflict();

    expect($response->json('message'))->toContain('debe ser entera');

    $context['product']->forceFill(['allow_fractional_quantity' => true])->save();
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload['number'] = 'FAC-FRACCIONARIA-PERMITIDA';
    $fractionalPurchase = $this->withHeaders($headers)
        ->postJson('/api/purchases', $payload)
        ->assertCreated()
        ->assertJsonPath('data.items.0.quantity', 1.5);

    $fractionalPurchaseId = (string) $fractionalPurchase->json('data.id');
    $fractionalItemId = (string) $fractionalPurchase->json('data.items.0.id');
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/purchases/{$fractionalPurchaseId}/receive", [])->assertOk();
    expect((float) Inventory::query()->where('product_id', $context['product']->id)->sum('stock'))->toBe(1.5);

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/purchases/{$fractionalPurchaseId}/returns", [
        'number' => 'DEV-FRACCIONARIA',
        'return_date' => today()->toDateString(),
        'reason' => 'Devolución parcial fraccionaria.',
        'items' => [['purchase_item_id' => $fractionalItemId, 'quantity' => '0.25']],
    ])->assertCreated();
    expect((float) Inventory::query()->where('product_id', $context['product']->id)->sum('stock'))->toBe(1.25);
});

function procurementContext(): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(), 'name' => 'Empresa Compras '.Str::random(5), 'trade_name' => 'Compras',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test', 'address' => 'Quito', 'environment' => 'test', 'active' => true,
    ]);
    $tax = Tax::query()->forceCreate(['company_id' => $company->id, 'name' => 'IVA 15%', 'percentage' => 15, 'sri_code' => '2', 'active' => true]);
    $product = Product::query()->forceCreate([
        'company_id' => $company->id, 'name' => 'Producto de compra', 'sku' => 'BUY-'.Str::upper(Str::random(6)),
        'type' => 'product', 'tax_id' => $tax->id, 'active' => true,
    ]);
    $warehouse = Warehouse::query()->create(['id' => (string) Str::uuid(), 'company_id' => $company->id, 'name' => 'Principal', 'active' => true]);

    return compact('company', 'tax', 'product', 'warehouse');
}

function procurementSupplier(string $companyId): Partner
{
    $supplier = Partner::query()->create([
        'company_id' => $companyId, 'type' => 'supplier', 'name' => 'Proveedor '.Str::random(5),
        'identification_type' => 'ruc', 'identification' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT), 'active' => true,
    ]);
    $supplier->roles()->create(['company_id' => $companyId, 'role' => 'supplier', 'active' => true]);

    return $supplier;
}

function purchasePayload(array $context, Partner $supplier): array
{
    return [
        'supplier_id' => $supplier->id, 'warehouse_id' => $context['warehouse']->id,
        'number' => 'FAC-'.Str::upper(Str::random(6)), 'issue_date' => today()->toDateString(),
        'due_date' => today()->addDays(30)->toDateString(), 'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id, 'tax_id' => $context['tax']->id,
            'warehouse_id' => $context['warehouse']->id, 'description' => 'Producto de compra',
            'quantity' => '10', 'unit_cost' => '10.00', 'discount' => '10.00',
        ]],
    ];
}

function procurementHeaders(string $companyId): array
{
    $user = User::query()->create([
        'id' => (string) Str::uuid(), 'company_id' => $companyId, 'name' => 'Comprador',
        'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $names = [
        'partners.create', 'partners.read', 'purchases.create', 'purchases.read', 'purchases.update',
        'purchases.receive', 'purchases.cancel', 'purchases.return', 'purchases.attach',
        'payables.read', 'payables.pay', 'payables.reverse', 'inventory.read', 'products.read',
    ];
    $permissions = collect($names)->map(fn (string $name) => Permission::query()->firstOrCreate(['name' => $name], [
        'id' => (string) Str::uuid(), 'description' => $name, 'active' => true,
    ]));
    $role = Role::query()->create(['id' => (string) Str::uuid(), 'name' => 'Compras '.Str::random(8), 'active' => true]);
    $role->permissions()->sync($permissions->pluck('id'));
    $user->roles()->sync([$role->id]);

    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user), 'Idempotency-Key' => (string) Str::uuid()];
}
