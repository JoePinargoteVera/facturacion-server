<?php

use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentPrintEvent;
use App\Models\Inventory;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\Permission;
use App\Models\PosRefund;
use App\Models\PosSuspendedSale;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Promotion;
use App\Models\Receivable;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Tax;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CashSessionService;
use App\Services\CreditNoteSettlementService;
use App\Services\PaymentLedgerService;
use App\Services\PromotionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
});

it('genera códigos de caja únicos entre cajas existentes y solo elimina cajas sin actividad', function (): void {
    $context = posCashContext();
    $headers = posCashHeaders($context['user']);
    $payload = ['name' => 'Caja temporal', 'active' => true, 'warehouse_id' => $context['warehouse']->id];

    $this->withHeaders($headers)->postJson('/api/cash-registers', $payload)
        ->assertCreated()->assertJsonPath('data.code', 'CAJ-001')->json('data.id');
    $secondId = $this->withHeaders($headers)->postJson('/api/cash-registers', $payload)
        ->assertCreated()->assertJsonPath('data.code', 'CAJ-002')->json('data.id');
    $this->withHeaders($headers)->deleteJson("/api/cash-registers/{$secondId}")->assertOk();
    $this->assertDatabaseMissing('cash_registers', ['id' => $secondId]);

    $this->withHeaders($headers)->postJson('/api/cash-registers', $payload)
        ->assertCreated()->assertJsonPath('data.code', 'CAJ-002');

    openPosSession($this, $context, '0.00');
    $this->withHeaders($headers)->deleteJson("/api/cash-registers/{$context['register']->id}")
        ->assertConflict();
    $this->assertDatabaseHas('cash_registers', ['id' => $context['register']->id]);
});

it('calcula el IVA de un servicio con precio editado incluido o adicional', function (bool $taxIncluded, string $enteredPrice): void {
    $context = posCashContext();
    $context['tax']->forceFill(['name' => 'IVA 15%', 'percentage' => 15, 'sri_code' => '4'])->save();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '115.00', 'received_amount' => '115.00'],
    ], $enteredPrice);
    $payload['items'][0]['tax_included'] = $taxIncluded;
    $payload['is_final_consumer'] = false;
    $payload['partner_id'] = $context['partner']->id;

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted();

    expect((float) $response->json('data.document.total'))->toBe(115.0)
        ->and((float) $response->json('data.document.items.0.source_unit_price'))->toBe((float) $enteredPrice)
        ->and((float) $response->json('data.document.items.0.unit_price'))->toBe(100.0)
        ->and((float) $response->json('data.document.items.0.tax_amount'))->toBe(15.0)
        ->and((bool) $response->json('data.document.items.0.tax_included'))->toBe($taxIncluded);
})->with([
    'IVA incluido' => [true, '115.00'],
    'IVA adicional' => [false, '100.00'],
]);

it('guarda el precio modificado en el cobro y en el comprobante', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = (string) Str::uuid();

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '17.50', 'received_amount' => '17.50'],
    ], '17.50'))->assertAccepted();

    expect((float) $response->json('data.document.total'))->toBe(17.5)
        ->and((float) $response->json('data.document.items.0.source_unit_price'))->toBe(17.5)
        ->and((float) Payment::query()->value('amount'))->toBe(17.5);
});

it('permite elegir un IVA activo en POS cuando el producto no tiene impuesto configurado', function (): void {
    $context = posCashContext();
    $context['tax']->forceFill(['name' => 'IVA 15%', 'percentage' => 15, 'sri_code' => '4'])->save();
    $context['product']->forceFill(['tax_id' => null])->save();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '11.50', 'received_amount' => '11.50'],
    ]);

    $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)
        ->assertAccepted()
        ->assertJsonPath('data.document.items.0.tax_rate', 15)
        ->assertJsonPath('data.document.items.0.tax_amount', 1.5);
});

it('permite al cajero ajustar servicios y rechaza cambios de precio en productos físicos', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $sellerRole = Role::query()->create(['name' => 'Facturador', 'active' => true]);
    $sellerRole->permissions()->sync(collect(['pos.use', 'pos.sell'])->map(
        fn (string $name) => Permission::query()->firstOrCreate(['name' => $name], ['description' => $name, 'active' => true])->id
    )->all());
    $context['user']->roles()->sync([$sellerRole->id]);

    $physical = Product::query()->forceCreate([
        'company_id' => $context['company']->id, 'name' => 'Producto físico',
        'sku' => 'FISICO-1', 'type' => 'product', 'tax_id' => $context['tax']->id,
        'track_inventory' => true, 'active' => true,
    ]);
    ProductPrice::query()->create(['product_id' => $physical->id, 'price' => '10.000000', 'currency' => 'USD']);
    $payments = [['payment_method_id' => $context['cash']->id, 'amount' => '17.50', 'received_amount' => '17.50']];
    $physicalPayload = posSalePayload($context, $session, $payments, '17.50');
    $physicalPayload['items'][0]['product_id'] = $physical->id;
    $this->withHeaders($headers)->postJson('/api/pos/sales', $physicalPayload)->assertUnprocessable();

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)
        ->postJson('/api/pos/sales', posSalePayload($context, $session, $payments, '17.50'))
        ->assertAccepted()
        ->assertJsonPath('data.document.items.0.source_unit_price', 17.5);
});

it('solo aplica promociones vigentes cuando están activadas individualmente y en conjunto', function (): void {
    $context = posCashContext();
    $service = app(PromotionService::class);
    $line = ['product_id' => $context['product']->id, 'quantity' => '3', 'unit_price' => '10.00', 'discount' => '0.00'];
    $promotion = Promotion::query()->create([
        'company_id' => $context['company']->id, 'name' => 'Lleva 3 paga 2', 'active' => true,
        'scope' => 'product', 'product_id' => $context['product']->id, 'kind' => 'bundle', 'value' => 0,
        'buy_quantity' => 2, 'get_quantity' => 3, 'starts_at' => now()->subHour(), 'ends_at' => now()->addDay(),
    ]);
    // La primera promoción activa funciona sin configurar un interruptor global.
    expect((float) $service->apply($context['company']->id, [$line])['items'][0]['discount'])->toBe(10.0);
    $this->withHeaders(posCashHeaders($context['user']))->getJson('/api/promotions/today')
        ->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('data.0.active_now', true);

    $this->withHeaders(posCashHeaders($context['user']))->putJson('/api/promotions/enabled', ['enabled' => false])->assertOk();
    expect($service->apply($context['company']->id, [$line])['applied'])->toBe([]);
    $this->withHeaders(posCashHeaders($context['user']))->getJson('/api/promotions/today')
        ->assertOk()->assertJsonPath('enabled', false)->assertJsonCount(0, 'data');

    $this->withHeaders(posCashHeaders($context['user']))->putJson('/api/promotions/enabled', ['enabled' => true])->assertOk();
    expect((float) $service->apply($context['company']->id, [$line])['items'][0]['discount'])->toBe(10.0);

    $promotion->update(['active' => false]);
    expect($service->apply($context['company']->id, [$line])['applied'])->toBe([]);
    $promotion->update(['active' => true, 'ends_at' => now()->subMinute()]);
    expect($service->apply($context['company']->id, [$line])['applied'])->toBe([]);
});

it('recalcula la promoción al cobrar y persiste el descuento en la factura', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    Promotion::query()->create([
        'company_id' => $context['company']->id, 'name' => '20% POS', 'active' => true,
        'scope' => 'product', 'product_id' => $context['product']->id, 'kind' => 'percent', 'value' => 20,
        'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
    ]);
    $this->withHeaders($headers)->putJson('/api/promotions/enabled', ['enabled' => true])->assertOk();
    $headers['Idempotency-Key'] = (string) Str::uuid();

    $this->withHeaders($headers)->postJson('/api/pos/preview', [
        'currency' => 'USD', 'partner_id' => null, 'items' => posSalePayload($context, $session, [])['items'],
    ])->assertOk()->assertJsonPath('data.total', '8.00')->assertJsonPath('data.promotions.0.name', '20% POS');

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '8.00', 'received_amount' => '8.00'],
    ]))->assertAccepted();

    expect((float) $response->json('data.document.total'))->toBe(8.0)
        ->and((float) $response->json('data.document.items.0.source_discount'))->toBe(2.0)
        ->and((float) Payment::query()->value('amount'))->toBe(8.0);
});

it('mantiene turnos simultaneos en cajas distintas y cada cajero ve su propio turno', function (): void {
    $context = posCashContext();
    $otherUser = User::query()->create([
        'company_id' => $context['company']->id, 'name' => 'Segundo cajero',
        'email' => Str::lower(Str::random(10)).'@example.test',
        'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $otherUser->roles()->sync($context['user']->roles->pluck('id'));
    $otherWarehouse = Warehouse::query()->create([
        'company_id' => $context['company']->id, 'name' => 'Segunda bodega', 'active' => true,
    ]);
    $otherRegister = CashRegister::query()->create([
        'company_id' => $context['company']->id, 'warehouse_id' => $otherWarehouse->id,
        'name' => 'Caja 2', 'code' => 'POS-02', 'active' => true,
    ]);

    $first = $this->withHeaders(posCashHeaders($context['user']))->postJson('/api/cash-sessions/open', [
        'cash_register_id' => $context['register']->id, 'opening_amount' => '10.00',
    ])->assertCreated()->json('data.id');
    $second = $this->withHeaders(posCashHeaders($otherUser))->postJson('/api/cash-sessions/open', [
        'cash_register_id' => $otherRegister->id, 'opening_amount' => '20.00',
    ])->assertCreated()->json('data.id');

    $this->withHeaders(posCashHeaders($context['user']))->getJson('/api/pos/setup')
        ->assertOk()->assertJsonPath('data.session.id', $first);
    $this->withHeaders(posCashHeaders($otherUser))->getJson('/api/pos/setup')
        ->assertOk()->assertJsonPath('data.session.id', $second);
    expect(CashSession::query()->where('status', 'open')->count())->toBe(2);
});

it('expone la configuración de crédito de la empresa en el setup del POS', function (): void {
    $context = posCashContext();

    $this->withHeaders(posCashHeaders($context['user']))
        ->getJson('/api/pos/setup')
        ->assertOk()
        ->assertJsonPath('data.allow_credit_sales', true)
        ->assertJsonPath('data.taxes.0.id', $context['tax']->id)
        ->assertJsonPath('data.taxes.0.percentage', '0.00');
});

it('abre una caja con fondo inicial e impide doble apertura', function (): void {
    $context = posCashContext();
    $headers = posCashHeaders($context['user']);

    $opened = $this->withHeaders($headers)->postJson('/api/cash-sessions/open', [
        'cash_register_id' => $context['register']->id,
        'opening_amount' => '50.00',
        'notes' => 'Inicio del día',
    ])->assertCreated()->assertJsonPath('data.status', 'open')->assertJsonPath('data.opening_amount', '50.00');

    expect(CashSession::query()->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'opening')->value('amount'))->toBe('50.00');

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson('/api/cash-sessions/open', [
        'cash_register_id' => $context['register']->id,
        'opening_amount' => '0.00',
    ])->assertConflict();

    expect(CashSession::query()->count())->toBe(1)
        ->and($opened->json('data.id'))->toBe(CashSession::query()->value('id'));
});

it('calcula arqueo desde movimientos y deja el cierre inmutable', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '50.00');

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/movements", [
        'type' => 'cash_in', 'amount' => '100.00', 'reason' => 'Reposición de fondo',
    ])->assertCreated();
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/movements", [
        'type' => 'withdrawal', 'amount' => '20.00', 'reason' => 'Depósito bancario',
    ])->assertCreated();

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/close", [
        'counted_cash' => '125.00', 'notes' => 'Faltante justificado',
    ])->assertOk()
        ->assertJsonPath('data.expected_cash', '130.00')
        ->assertJsonPath('data.counted_cash', '125.00')
        ->assertJsonPath('data.difference', '-5.00')
        ->assertJsonPath('data.status', 'closed');

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/movements", [
        'type' => 'cash_in', 'amount' => '1.00', 'reason' => 'No permitido',
    ])->assertConflict();
});

it('registra efectivo neto sin convertir el cambio en egreso', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');

    $headers['Idempotency-Key'] = 'pos-change-'.Str::lower(Str::random(12));
    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '17.50', 'received_amount' => '20.00'],
    ], unitPrice: '17.50'))->assertAccepted()
        ->assertJsonPath('data.payments.0.amount', 17.5)
        ->assertJsonPath('data.payments.0.received_amount', 20)
        ->assertJsonPath('data.payments.0.change_amount', 2.5);

    expect(Payment::query()->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'sale')->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'sale')->value('amount'))->toBe('17.50')
        ->and(CashMovement::query()->where('type', 'cash_out')->count())->toBe(0)
        ->and($response->json('data.document.payment_status'))->toBe('paid');
});

it('concilia pago mixto y sólo el efectivo impacta caja', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '10.00');
    $headers['Idempotency-Key'] = 'pos-mixed-'.Str::lower(Str::random(12));

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '10.00', 'received_amount' => '10.00'],
        ['payment_method_id' => $context['transfer']->id, 'amount' => '12.00', 'reference' => 'TRX-001'],
        ['payment_method_id' => $context['card']->id, 'amount' => '8.00', 'reference' => 'V-001'],
    ], unitPrice: '30.00'))->assertAccepted()->assertJsonCount(3, 'data.payments');

    $response->assertJsonPath('data.document.seller.id', $context['user']->id)
        ->assertJsonPath('data.document.payments.1.reference', 'TRX-001')
        ->assertJsonPath('data.document.payments.2.payment_method.name', $context['card']->name)
        ->assertJsonStructure(['data' => ['document' => ['transaction_at']]]);

    expect(Payment::query()->count())->toBe(3)
        ->and(CashMovement::query()->where('type', 'sale')->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'sale')->value('amount'))->toBe('10.00');

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/close", ['counted_cash' => '20.00'])
        ->assertOk()->assertJsonPath('data.expected_cash', '20.00')->assertJsonPath('data.difference', '0.00');
});

it('conserva el importe recibido en medios no efectivos sin afectar caja', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '10.00');
    $headers['Idempotency-Key'] = 'pos-card-received-'.Str::lower(Str::random(12));

    $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        [
            'payment_method_id' => $context['card']->id,
            'amount' => '30.00',
            'received_amount' => '30.00',
            'reference' => 'V-RECEIVED-001',
        ],
    ], unitPrice: '30.00'))->assertAccepted()
        ->assertJsonPath('data.payments.0.amount', 30)
        ->assertJsonPath('data.payments.0.received_amount', 30)
        ->assertJsonPath('data.payments.0.change_amount', 0);

    expect(CashMovement::query()->where('type', 'sale')->count())->toBe(0)
        ->and(CashMovement::query()->where('type', 'opening')->sum('amount'))->toBe(10);
});

it('crea cartera por la parte a crédito y cobra la parte inmediata', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = 'pos-credit-'.Str::lower(Str::random(12));

    $payload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '10.00', 'received_amount' => '10.00'],
    ], unitPrice: '40.00');
    $payload['is_final_consumer'] = false;
    $payload['partner_id'] = $context['partner']->id;
    $payload['credit_amount'] = '30.00';
    $payload['payment_term_id'] = $context['term']->id;

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted()
        ->assertJsonPath('data.document.payment_status', 'partial')
        ->assertJsonPath('data.document.paid_amount', 10)
        ->assertJsonPath('data.document.balance', 30);

    $documentId = $response->json('data.document.id');
    expect(Receivable::query()->where('document_id', $documentId)->value('balance'))->toBe('30.00')
        ->and(CashMovement::query()->where('document_id', $documentId)->value('amount'))->toBe('10.00');
});

it('conserva la diferencia recibida como saldo a favor de un cliente identificado', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = 'pos-generate-advance-'.Str::lower(Str::random(8));
    $payload = posSalePayload($context, $session, [[
        'payment_method_id' => $context['cash']->id,
        'amount' => '10.00',
        'received_amount' => '15.00',
    ]]);
    $payload['partner_id'] = $context['partner']->id;
    $payload['is_final_consumer'] = false;
    $payload['keep_excess_as_advance'] = true;

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)
        ->assertAccepted()
        ->assertJsonCount(2, 'data.payments')
        ->assertJsonPath('data.payments.0.change_amount', 0)
        ->assertJsonPath('data.payments.1.unapplied_amount', 5)
        ->assertJsonPath('data.payments.1.is_advance', true);

    $advanceId = $response->json('data.payments.1.id');
    expect(Payment::query()->findOrFail($advanceId)->document_id)->toBeNull()
        ->and((float) CashMovement::query()->where('type', 'sale')->sum('amount'))->toBe(10.0)
        ->and((float) CashMovement::query()->where('type', 'cash_in')->sum('amount'))->toBe(5.0);
});

it('consulta y utiliza un saldo a favor anterior en una venta futura', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $advance = Payment::query()->create([
        'company_id' => $context['company']->id,
        'partner_id' => $context['partner']->id,
        'batch_id' => (string) Str::uuid(),
        'direction' => 'inbound',
        'entry_type' => 'receipt',
        'method' => 'cash',
        'payment_method_id' => $context['cash']->id,
        'amount' => '25.00',
        'currency' => 'USD',
        'payment_date' => now(),
        'created_by' => $context['user']->id,
    ]);

    $this->withHeaders($headers)->getJson("/api/pos/customers/{$context['partner']->id}/credits")
        ->assertOk()
        ->assertJsonPath('data.total', 25)
        ->assertJsonPath('data.credits.0.payment_id', $advance->id);

    $headers['Idempotency-Key'] = 'pos-use-advance-'.Str::lower(Str::random(8));
    $payload = posSalePayload($context, $session, []);
    $payload['partner_id'] = $context['partner']->id;
    $payload['is_final_consumer'] = false;
    $payload['advance_allocations'] = [['payment_id' => $advance->id, 'amount' => '10.00']];

    $response = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)
        ->assertAccepted()
        ->assertJsonPath('data.applied_credits.0.amount', 10);

    expect((float) $advance->fresh()->allocations()->where('document_id', $response->json('data.document.id'))->sum('amount'))->toBe(10.0)
        ->and((string) app(PaymentLedgerService::class)->availableAmount($advance->fresh()))->toBe('15.00')
        ->and(CashMovement::query()->where('type', 'sale')->count())->toBe(0);
});

it('hace cobrar idempotente sin duplicar documento pago inventario ni caja', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = 'pos-retry-'.Str::lower(Str::random(12));
    $payload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '10.00', 'received_amount' => '10.00'],
    ]);

    $first = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted();
    $second = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted()->assertHeader('Idempotency-Replayed', 'true');

    expect($second->json('data.document.id'))->toBe($first->json('data.document.id'))
        ->and(Document::query()->where('is_pos', true)->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'sale')->count())->toBe(1);
});

it('suspende una venta sin efectos y permite recuperarla', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $headers['Idempotency-Key'] = 'pos-park-'.Str::lower(Str::random(12));
    $payload = posSalePayload($context, $session, []);
    unset($payload['payments'], $payload['credit_amount']);
    $payload['total'] = '10.00';

    $parked = $this->withHeaders($headers)->postJson('/api/pos/suspended-sales', $payload)->assertCreated()
        ->assertJsonPath('data.pos_status', 'suspended')
        ->assertJsonPath('data.status', 'suspended');

    expect(Document::query()->count())->toBe(0)
        ->and(PosSuspendedSale::query()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(0)
        ->and(CashMovement::query()->where('type', 'sale')->count())->toBe(0);

    $this->withHeaders($headers)->postJson('/api/pos/suspended-sales/'.$parked->json('data.id').'/resume')
        ->assertOk()->assertJsonPath('data.pos_status', 'suspended');

    expect(Document::query()->count())->toBe(0)
        ->and(PosSuspendedSale::query()->count())->toBe(1);

    $headers['Idempotency-Key'] = 'pos-complete-'.Str::lower(Str::random(12));
    $salePayload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '10.00', 'received_amount' => '10.00'],
    ]);
    $salePayload['suspended_sale_id'] = $parked->json('data.id');
    $this->withHeaders($headers)->postJson('/api/pos/sales', $salePayload)->assertAccepted();

    expect(Document::query()->count())->toBe(1)
        ->and(PosSuspendedSale::query()->count())->toBe(0);
});

it('audita impresiones y consolida el dashboard por turno', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '5.00');
    $headers['Idempotency-Key'] = 'pos-print-'.Str::lower(Str::random(12));
    $sale = $this->withHeaders($headers)->postJson('/api/pos/sales', posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '10.00', 'received_amount' => '10.00'],
    ]))->assertAccepted();

    $this->withHeaders($headers)->postJson('/api/pos/sales/'.$sale->json('data.document.id').'/prints', [
        'document_kind' => 'ticket', 'paper_width_mm' => 80,
    ])->assertCreated()->assertJsonPath('data.print_count', 1);

    $dashboard = $this->withHeaders($headers)->getJson('/api/cash-sessions/dashboard?status=open')
        ->assertOk()->assertJsonPath('data.totals.sessions', 1)
        ->assertJsonPath('data.totals.sales', '10.00')
        ->assertJsonPath('data.rows.0.session.id', $session->id);

    expect(DocumentPrintEvent::query()->where('document_id', $sale->json('data.document.id'))->count())->toBe(1)
        ->and($dashboard->json('data.rows.0.payments_by_method.Efectivo'))->toBe('10.00');
});

it('envía diferencias sobre tolerancia a aprobación y valida el conteo por denominación', function (): void {
    $context = posCashContext();
    $context['register']->update(['settings' => ['difference_tolerance' => '1.00', 'denominations' => [5, 10], 'receipt_width_mm' => 80]]);
    $adminRole = $context['user']->roles()->firstOrFail();
    $role = Role::query()->create(['name' => 'Cajero '.Str::random(5), 'active' => true]);
    foreach (['cash.open', 'cash.close', 'pos.use'] as $name) {
        $permission = Permission::query()->create(['name' => $name, 'active' => true]);
        $role->permissions()->attach($permission->id);
    }
    $context['user']->roles()->sync([$role->id]);
    [$session, $headers] = openPosSession($this, $context, '20.00');

    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/cash-sessions/{$session->id}/close", [
        'counted_cash' => '15.00',
        'difference_reason' => 'Faltante documentado',
        'count_breakdown' => [['denomination' => '5.00', 'quantity' => 3]],
    ])->assertStatus(202)
        ->assertJsonPath('data.status', 'closing')
        ->assertJsonPath('data.difference', '-5.00');

    $supervisor = User::query()->create([
        'company_id' => $context['company']->id, 'name' => 'Supervisor POS',
        'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $supervisor->roles()->sync([$adminRole->id]);
    $supervisorHeaders = posCashHeaders($supervisor);
    $this->withHeaders($supervisorHeaders)->postJson("/api/cash-sessions/{$session->id}/approve-close")
        ->assertOk()->assertJsonPath('data.status', 'closed');

    expect($session->fresh()->approved_by)->toBe($supervisor->id);
});

it('reembolsa parcialmente sin alterar la venta original ni duplicar el reintento', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '0.00');
    $salePayload = posSalePayload($context, $session, [
        ['payment_method_id' => $context['cash']->id, 'amount' => '50.00', 'received_amount' => '50.00'],
    ]);
    $salePayload['items'][0]['quantity'] = '5';
    $headers['Idempotency-Key'] = 'pos-sale-refund-'.Str::lower(Str::random(10));
    $sale = $this->withHeaders($headers)->postJson('/api/pos/sales', $salePayload)->assertAccepted();
    $documentId = $sale->json('data.document.id');
    $documentItemId = $sale->json('data.document.items.0.id');
    $original = Document::query()->findOrFail($documentId);

    $refundPayload = [
        'cash_session_id' => $session->id,
        'payment_method_id' => $context['cash']->id,
        'reason' => 'Cliente devolvio dos unidades',
        'reference' => null,
        'restock' => false,
        'items' => [['document_item_id' => $documentItemId, 'quantity' => '2']],
    ];
    $headers['Idempotency-Key'] = 'pos-refund-'.Str::lower(Str::random(10));
    $first = $this->withHeaders($headers)->postJson("/api/pos/sales/{$documentId}/refunds", $refundPayload)
        ->assertCreated()
        ->assertJsonPath('data.total', '20.00')
        ->assertJsonPath('data.fiscal_status', 'not_permitted');
    $this->withHeaders($headers)->postJson("/api/pos/sales/{$documentId}/refunds", $refundPayload)
        ->assertCreated()
        ->assertHeader('Idempotency-Replayed', 'true')
        ->assertJsonPath('data.id', $first->json('data.id'));

    expect(PosRefund::query()->count())->toBe(1)
        ->and(CashMovement::query()->where('type', 'refund')->where('direction', 'out')->value('amount'))->toBe('20.00')
        ->and($original->fresh()->total)->toBe($original->total)
        ->and($original->fresh()->status)->toBe($original->status);

    $headers['Idempotency-Key'] = 'pos-over-refund-'.Str::lower(Str::random(10));
    $refundPayload['items'][0]['quantity'] = '4';
    $this->withHeaders($headers)->postJson("/api/pos/sales/{$documentId}/refunds", $refundPayload)
        ->assertConflict();
});

function posCashContext(): array
{
    $company = Company::query()->create([
        'name' => 'POS Test '.Str::random(5), 'trade_name' => 'POS',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test', 'address' => 'Quito',
        'environment' => 'test', 'allow_credit_sales' => true, 'active' => true,
    ]);
    $user = User::query()->create([
        'company_id' => $company->id, 'name' => 'Cajero POS',
        'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $role = Role::query()->create(['name' => 'Admin', 'active' => true]);
    $user->roles()->sync([$role->id]);
    $warehouse = Warehouse::query()->create(['company_id' => $company->id, 'name' => 'Bodega POS', 'active' => true]);
    $register = CashRegister::query()->create([
        'company_id' => $company->id, 'warehouse_id' => $warehouse->id,
        'name' => 'Caja 1', 'code' => 'POS-01', 'establishment' => '001', 'emission_point' => '001', 'active' => true,
    ]);
    $tax = Tax::query()->forceCreate(['company_id' => $company->id, 'name' => 'IVA 0%', 'percentage' => 0, 'sri_code' => '0', 'active' => true]);
    $product = Product::query()->forceCreate([
        'company_id' => $company->id, 'name' => 'Servicio POS', 'sku' => 'POS-'.Str::upper(Str::random(5)),
        'type' => 'service', 'track_inventory' => false, 'allow_fractional_quantity' => true,
        'tax_id' => $tax->id, 'tax_included' => false, 'active' => true,
    ]);
    ProductPrice::query()->create(['product_id' => $product->id, 'price' => '10.000000', 'currency' => 'USD']);
    $partner = Partner::query()->create([
        'company_id' => $company->id, 'type' => 'customer', 'name' => 'Cliente POS',
        'identification_type' => 'ruc', 'identification' => '1790012345001', 'active' => true,
    ]);
    $cash = PaymentMethod::query()->create([
        'company_id' => $company->id, 'name' => 'Efectivo', 'sri_code' => '01', 'type' => 'cash',
        'affects_cash' => true, 'requires_reference' => false, 'active' => true,
    ]);
    $transfer = PaymentMethod::query()->create([
        'company_id' => $company->id, 'name' => 'Transferencia', 'sri_code' => '20', 'type' => 'bank_transfer',
        'affects_cash' => false, 'requires_reference' => true, 'active' => true,
    ]);
    $card = PaymentMethod::query()->create([
        'company_id' => $company->id, 'name' => 'Tarjeta', 'sri_code' => '19', 'type' => 'card',
        'affects_cash' => false, 'requires_reference' => false, 'active' => true,
    ]);
    $term = PaymentTerm::query()->create(['company_id' => $company->id, 'name' => '30 días', 'days' => 30, 'active' => true]);
    Sequence::query()->create([
        'company_id' => $company->id, 'document_type' => 'invoice', 'establishment' => '001',
        'emission_point' => '001', 'current_number' => 0, 'active' => true,
    ]);

    return compact('company', 'user', 'warehouse', 'register', 'tax', 'product', 'partner', 'cash', 'transfer', 'card', 'term');
}

it('vincula la nota fiscal a una devolución POS sin repetir el inventario ni el efectivo', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '20.00');
    $payload = posSalePayload($context, $session, [['payment_method_id' => $context['cash']->id, 'amount' => '30.00']], '10.00');
    $payload['partner_id'] = $context['partner']->id;
    $payload['is_final_consumer'] = false;
    $payload['items'][0]['quantity'] = '3';
    $sale = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted();
    $invoice = Document::query()->findOrFail($sale->json('data.document.id'));
    $invoice->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $refund = $this->withHeaders($headers)->postJson("/api/pos/sales/{$invoice->id}/refunds", [
        'cash_session_id' => $session->id, 'payment_method_id' => $context['cash']->id, 'reason' => 'Devolución identificada',
        'restock' => true, 'items' => [['document_item_id' => $invoice->items->first()->id, 'quantity' => '1']],
    ])->assertCreated()->assertJsonPath('data.fiscal_status', 'credit_note_required');
    $stockAfterReturn = (string) Inventory::query()->where('product_id', $context['product']->id)->sum('stock');
    $cashAfterReturn = app(CashSessionService::class)->expectedCash($session);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $noteId = $this->withHeaders($headers)->postJson('/api/credit-notes', [
        'original_document_id' => $invoice->id, 'pos_refund_id' => $refund->json('data.id'),
        'kind' => 'return', 'reason' => 'Devolución identificada', 'restock' => true, 'items' => [],
    ])->assertAccepted()->assertJsonPath('data.restock', false)->json('data.id');
    $note = Document::query()->findOrFail($noteId);
    $note->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    $service = app(CreditNoteSettlementService::class);
    $service->applyAuthorized($note);
    $service->applyAuthorized($note);
    expect((string) Inventory::query()->where('product_id', $context['product']->id)->sum('stock'))->toBe($stockAfterReturn)
        ->and((string) app(CashSessionService::class)->expectedCash($session))->toBe((string) $cashAfterReturn)
        ->and(PosRefund::query()->findOrFail($refund->json('data.id'))->fiscal_status)->toBe('credit_note_issued')
        ->and((string) $service->available($note))->toBe('0.00')
        ->and(CashMovement::query()->where('type', 'refund')->count())->toBe(1);
});

it('registra el reembolso de una nota independiente y lo concilia en el cierre de caja', function (): void {
    $context = posCashContext();
    [$session, $headers] = openPosSession($this, $context, '20.00');
    $payload = posSalePayload($context, $session, [['payment_method_id' => $context['cash']->id, 'amount' => '30.00']], '10.00');
    $payload['partner_id'] = $context['partner']->id;
    $payload['is_final_consumer'] = false;
    $payload['items'][0]['quantity'] = '3';
    $sale = $this->withHeaders($headers)->postJson('/api/pos/sales', $payload)->assertAccepted();
    $invoice = Document::query()->findOrFail($sale->json('data.document.id'));
    $invoice->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $id = $this->withHeaders($headers)->postJson('/api/credit-notes', [
        'original_document_id' => $invoice->id, 'kind' => 'return', 'reason' => 'Devolución sin reintegro',
        'items' => [['document_item_id' => $invoice->items->first()->id, 'quantity' => '1']],
    ])->assertAccepted()->json('data.id');
    $note = Document::query()->findOrFail($id);
    $note->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    app(CreditNoteSettlementService::class)->applyAuthorized($note);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson("/api/credit-notes/{$id}/refund", [
        'amount' => '10.00', 'payment_method_id' => $context['cash']->id, 'cash_session_id' => $session->id,
    ])->assertCreated()->assertJsonPath('data.available_credit', '0.00');
    $report = app(CashSessionService::class)->report($session);
    expect($report['expected_cash'])->toBe('40.00')
        ->and($report['collected_total'])->toBe('20.00')
        ->and($report['sales_total'])->toBe('20.00')
        ->and($report['credit_total'])->toBe('0.00')
        ->and($report['payments_by_method']['Efectivo'])->toBe('20.00');
});

function posCashHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user), 'Idempotency-Key' => (string) Str::uuid()];
}

function openPosSession($test, array $context, string $opening): array
{
    $headers = posCashHeaders($context['user']);
    $id = $test->withHeaders($headers)->postJson('/api/cash-sessions/open', [
        'cash_register_id' => $context['register']->id, 'opening_amount' => $opening,
    ])->assertCreated()->json('data.id');

    return [CashSession::query()->findOrFail($id), $headers];
}

function posSalePayload(array $context, CashSession $session, array $payments, string $unitPrice = '10.00'): array
{
    return [
        'cash_session_id' => $session->id,
        'partner_id' => null,
        'is_final_consumer' => true,
        'credit_amount' => '0.00',
        'keep_excess_as_advance' => false,
        'advance_allocations' => [],
        'payments' => $payments,
        'currency' => 'USD',
        'items' => [[
            'product_id' => $context['product']->id,
            'tax_id' => $context['tax']->id,
            'description' => 'Servicio POS',
            'quantity' => '1',
            'unit_price' => $unitPrice,
            'discount' => '0.00',
        ]],
    ];
}
