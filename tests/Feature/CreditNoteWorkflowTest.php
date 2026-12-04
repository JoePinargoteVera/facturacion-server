<?php

use App\Actions\CreateInvoiceAction;
use App\Models\Company;
use App\Models\CreditNoteSettlement;
use App\Models\Document;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Receivable;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\Tax;
use App\Models\User;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Services\CreditNoteSettlementService;
use App\Services\InvoiceService;
use App\Services\InvoiceSnapshotService;
use App\Services\SriService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Carbon::setTestNow('2026-10-22 12:00:00');
});
afterEach(fn () => Carbon::setTestNow());

it('conserva IVA histórico, reserva cantidades e impide duplicados por reintento', function (): void {
    $c = creditNoteContext();
    $c['tax']->update(['percentage' => 12]);
    $payload = creditNotePayload($c);
    $first = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', $payload)
        ->assertAccepted()->assertJsonPath('data.type', 'credit_note')->assertJsonPath('data.tax_total', 1.5);
    $this->withHeaders($c['headers'])->postJson('/api/credit-notes', $payload)
        ->assertAccepted()->assertHeader('Idempotency-Replayed', 'true')->assertJsonPath('data.id', $first->json('data.id'));
    expect(Document::query()->where('type', 'credit_note')->count())->toBe(1)
        ->and($c['invoice']->fresh()->total)->toBe('34.50');
    $payload['items'][0]['quantity'] = '3';
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])->postJson('/api/credit-notes', $payload)->assertStatus(422);
});

it('exige secuencia de producción y genera código 04 y XML conforme al XSD oficial', function (): void {
    $c = creditNoteContext('prod');
    $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertStatus(422);
    expect(Document::query()->where('type', 'credit_note')->count())->toBe(0);
    Sequence::query()->create(['company_id' => $c['company']->id, 'document_type' => 'credit_note',
        'establishment' => '001', 'emission_point' => '009', 'current_number' => 12, 'active' => true]);
    $response = $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted()->assertJsonPath('data.number', '001-009-000000013');
    $note = Document::query()->findOrFail($response->json('data.id'));
    $xml = app(SriService::class)->generateXml($note);
    expect(substr($note->access_key, 8, 2))->toBe('04')
        ->and(substr($note->access_key, 23, 1))->toBe('2')
        ->and($xml)->toContain('<notaCredito', '<codDoc>04</codDoc>', '<ambiente>2</ambiente>', '<numDocModificado>001-001-000000050</numDocModificado>');
});

it('respeta el ambiente de la clave anterior y filtra facturas al cambiar a producción', function (): void {
    $c = creditNoteContext();
    $invoice = $c['invoice'];
    $invoice->update(['issued_snapshot' => null]);
    $this->withHeaders($c['headers'])->getJson('/api/credit-notes/options')
        ->assertOk()->assertJsonPath('data.invoices.0.id', $invoice->id);

    $this->withHeaders($c['headers'])->putJson('/api/companies/'.$c['company']->id, ['environment' => 'prod'])
        ->assertOk()->assertJsonPath('data.environment', 'prod');
    expect(app(SriService::class)->generateXml($invoice->fresh()))->toContain('<ambiente>1</ambiente>');
    $this->withHeaders($c['headers'])->getJson('/api/credit-notes/options')
        ->assertOk()->assertJsonCount(0, 'data.invoices');
    $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertStatus(422);

    $productionInvoice = $invoice->replicate(['id', 'number', 'access_key']);
    $productionInvoice->unsetRelations()->forceFill(['number' => '001-001-000000051']);
    $productionInvoice->access_key = app(InvoiceService::class)->generateAccessKey($productionInvoice, '001', '001', '000000051');
    $productionInvoice->save();
    expect(substr($productionInvoice->access_key, 23, 1))->toBe('2');
    $this->withHeaders($c['headers'])->getJson('/api/credit-notes/options')
        ->assertOk()->assertJsonCount(1, 'data.invoices')->assertJsonPath('data.invoices.0.id', $productionInvoice->id);
});

it('aplica la cartera solo al autorizar y tolera la repetición del worker sin duplicar efectos', function (): void {
    $c = creditNoteContext();
    $receivable = Receivable::query()->create(['company_id' => $c['company']->id, 'partner_id' => $c['partner']->id,
        'document_id' => $c['invoice']->id, 'installment_number' => 1, 'due_date' => '2026-11-22',
        'amount' => '34.50', 'paid_amount' => '0.00', 'balance' => '34.50', 'status' => 'open']);
    $c['invoice']->update(['sale_condition' => 'credit', 'balance' => '34.50', 'paid_amount' => '0.00', 'payment_status' => 'unpaid']);
    $response = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted();
    $note = Document::query()->findOrFail($response->json('data.id'));
    expect($receivable->fresh()->balance)->toBe('34.50');
    $xml = app(SriService::class)->generateXml($note);
    $parameters = (new ReflectionClass(SriService::class))->getConstructor()->getParameters();
    $service = Mockery::mock(SriService::class, array_map(fn ($p) => app($p->getType()->getName()), $parameters))->makePartial();
    $service->shouldReceive('signXml')->once()->andReturn($xml);
    $service->shouldReceive('send')->once()->andReturn(['estado' => 'RECIBIDA']);
    $service->shouldReceive('authorize')->twice()->andReturn(
        ['autorizaciones' => []],
        ['autorizaciones' => ['autorizacion' => ['estado' => 'AUTORIZADO', 'numeroAutorizacion' => $note->access_key,
            'fechaAutorizacion' => now()->toISOString(), 'comprobante' => $xml]]],
    );
    $service->process($note, $note->sriProcess);
    expect($receivable->fresh()->balance)->toBe('34.50');
    $service->process($note->fresh(), $note->sriProcess()->first());
    $service->process($note->fresh(), $note->sriProcess()->first());
    expect($receivable->fresh()->balance)->toBe('23.00')
        ->and($receivable->fresh()->paid_amount)->toBe('0.00')
        ->and($receivable->fresh()->credited_amount)->toBe('11.50')
        ->and($c['invoice']->fresh()->total)->toBe('34.50')
        ->and($c['invoice']->fresh()->credited_amount)->toBe('11.50')
        ->and(CreditNoteSettlement::query()->count())->toBe(1);
    $artifacts = app(AuthorizedInvoiceArtifacts::class);
    expect($artifacts->authorizedXml($note->fresh()))->toContain('<notaCredito')
        ->and($artifacts->rideData($note->fresh())['document']['label'])->toBe('NOTA DE CRÉDITO')
        ->and($artifacts->rideData($note->fresh())['document']['modified_number'])->toBe($c['invoice']->number)
        ->and($artifacts->ridePdf($note->fresh()))->toStartWith('%PDF');
});

it('libera un borrador descartado y permite descuentos sin devolver inventario', function (): void {
    $c = creditNoteContext();
    $payload = [...creditNotePayload($c), 'issue_now' => false];
    $id = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', $payload)->assertCreated()->json('data.id');
    $this->withHeaders($c['headers'])->postJson("/api/credit-notes/{$id}/discard")->assertOk();
    $payload['kind'] = 'discount';
    $payload['items'] = [['document_item_id' => $c['invoice']->items->first()->id, 'base_amount' => '5.00']];
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', $payload)->assertCreated()->assertJsonPath('data.total', 5.75);
});

it('bloquea consumidor final, facturas sin autorización y referencias de otra empresa', function (): void {
    $c = creditNoteContext();
    $other = creditNoteContext();
    $this->withHeaders($c['headers'])->postJson('/api/credit-notes', [...creditNotePayload($c), 'original_document_id' => $other['invoice']->id])->assertNotFound();
    $c['invoice']->update(['is_final_consumer' => true]);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', creditNotePayload($c))->assertStatus(422);
    $c['invoice']->update(['is_final_consumer' => false, 'status' => 'issued']);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', creditNotePayload($c))->assertStatus(422);
});

it('reembolsa solo el saldo autorizado, exige referencia y conserva idempotencia', function (): void {
    $c = creditNoteContext();
    $id = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted()->json('data.id');
    $note = Document::query()->findOrFail($id);
    $note->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    app(CreditNoteSettlementService::class)->applyAuthorized($note);
    $data = ['amount' => '11.50', 'payment_method_id' => $c['method']->id];
    $this->withHeaders($c['headers'])->postJson("/api/credit-notes/{$id}/refund", $data)->assertStatus(422);
    $data['reference'] = 'TRANSFERENCIA-01';
    $headers = [...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()];
    $this->withHeaders($headers)->postJson("/api/credit-notes/{$id}/refund", $data)->assertCreated()->assertJsonPath('data.available_credit', '0.00');
    $this->withHeaders($headers)->postJson("/api/credit-notes/{$id}/refund", $data)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    expect(CreditNoteSettlement::query()->count())->toBe(1);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/credit-notes/{$id}/refund", [...$data, 'amount' => '0.01'])->assertStatus(422);
});

it('distribuye el último centavo sin exceder el IVA ni el importe de la factura original', function (): void {
    $c = creditNoteContext();
    $line = $c['invoice']->items->first();
    $line->update(['unit_price' => '0.05', 'source_unit_price' => '0.05', 'subtotal' => '0.15', 'tax_amount' => '0.02', 'total' => '0.17']);
    $c['invoice']->update(['subtotal' => '0.15', 'tax_total' => '0.02', 'total' => '0.17']);
    $c['invoice']->load('items');
    $c['invoice']->update(['issued_snapshot' => app(InvoiceSnapshotService::class)->capture($c['invoice'])]);
    foreach (range(1, 3) as $i) {
        $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted();
    }
    expect((string) Document::query()->where('type', 'credit_note')->sum('total'))->toBe('0.17');
    expect((float) Document::query()->where('type', 'credit_note')->sum('tax_total'))->toBe(0.02);
});

it('aplica un saldo a favor a otra factura del cliente sin registrarlo como dinero cobrado', function (): void {
    $c = creditNoteContext();
    $id = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted()->json('data.id');
    $note = Document::query()->findOrFail($id);
    $note->update(['status' => 'authorized', 'sri_status' => 'authorized']);
    app(CreditNoteSettlementService::class)->applyAuthorized($note);
    $target = $c['invoice']->replicate(['id', 'number', 'access_key', 'issued_snapshot']);
    $target->number = '001-001-000000051';
    $target->access_key = app(InvoiceService::class)->generateAccessKey($target, '001', '001', '000000051');
    $target->balance = '34.50';
    $target->paid_amount = '0.00';
    $target->sale_condition = 'credit';
    $target->save();
    $receivable = Receivable::query()->create(['company_id' => $c['company']->id, 'partner_id' => $c['partner']->id,
        'document_id' => $target->id, 'installment_number' => 1, 'due_date' => '2026-11-22', 'amount' => '34.50',
        'paid_amount' => '0.00', 'balance' => '34.50', 'status' => 'open']);
    $c['company']->update(['environment' => 'prod']);
    $target->unsetRelation('company');
    $target->update(['access_key' => app(InvoiceService::class)->generateAccessKey($target, '001', '001', '000000051')]);
    $this->withHeaders($c['headers'])->getJson("/api/credit-notes/{$id}/receivables")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/credit-notes/{$id}/apply", ['receivable_id' => $receivable->id, 'amount' => '5.00'])
        ->assertStatus(422);
    expect($receivable->fresh()->balance)->toBe('34.50');

    $c['company']->update(['environment' => 'test']);
    $target->unsetRelation('company');
    $target->update(['access_key' => app(InvoiceService::class)->generateAccessKey($target, '001', '001', '000000051')]);
    $this->withHeaders($c['headers'])->postJson("/api/credit-notes/{$id}/apply", [
        'receivable_id' => $receivable->id, 'amount' => '5.00',
    ])->assertOk()->assertJsonPath('data.available_credit', '6.50')
        ->assertJsonPath('data.settlements.0.document_number', $target->number);
    expect($receivable->fresh()->balance)->toBe('29.50')
        ->and($receivable->fresh()->paid_amount)->toBe('0.00')
        ->and($target->fresh()->balance)->toBe('29.50');
});

it('descarta un rechazo de recepción y conserva el bloqueo de un documento recibido', function (): void {
    $c = creditNoteContext();
    $id = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted()->json('data.id');
    $note = Document::query()->findOrFail($id);
    $note->update(['status' => 'rejected', 'sri_status' => 'rejected']);
    $note->sriProcess()->update(['state' => 'rejected', 'reception_accepted_at' => now()]);
    $this->withHeaders($c['headers'])->postJson("/api/credit-notes/{$id}/discard")->assertStatus(409);
    $note->sriProcess()->update(['reception_accepted_at' => null]);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/credit-notes/{$id}/discard")->assertOk()->assertJsonPath('data.status', 'cancelled');
});

it('reanuda una autorización fallida conservando número, instantánea y recepción aceptada', function (): void {
    $c = creditNoteContext();
    $id = $this->withHeaders($c['headers'])->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted()->json('data.id');
    $note = Document::query()->findOrFail($id);
    $key = $note->access_key;
    $snapshot = $note->issued_snapshot;
    $note->update(['sri_status' => 'error']);
    $note->sriProcess()->update(['state' => 'failed', 'stage' => 'authorizing', 'reception_accepted_at' => now()]);
    $c['company']->update(['environment' => 'prod']);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/api/credit-notes/{$id}/issue")->assertAccepted()->assertJsonPath('data.access_key', $key);
    expect($note->sriProcess()->first()->reception_accepted_at)->not->toBeNull()
        ->and($note->fresh()->issued_snapshot)->toBe($snapshot)
        ->and(Sequence::query()->where('document_type', 'credit_note')->value('current_number'))->toBe(1);
});

it('limita la anulación total por antigüedad y por ajustes anteriores', function (): void {
    $c = creditNoteContext();
    $payload = [...creditNotePayload($c), 'kind' => 'cancellation', 'items' => []];
    $c['invoice']->update(['issue_date' => '2025-10-21']);
    $this->withHeaders($c['headers'])->postJson('/api/credit-notes', $payload)->assertStatus(422);
    $c['invoice']->update(['issue_date' => '2026-10-22']);
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', creditNotePayload($c))->assertAccepted();
    $this->withHeaders([...$c['headers'], 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson('/api/credit-notes', $payload)->assertStatus(422);
});

function creditNoteContext(string $environment = 'test'): array
{
    $company = Company::query()->create(['name' => 'La Selecta', 'ruc' => '179'.random_int(1000000, 9999999).'001',
        'email' => Str::uuid().'@example.test', 'address' => 'Quito', 'environment' => $environment]);
    $partner = Partner::query()->create(['company_id' => $company->id, 'type' => 'customer', 'name' => 'Cliente histórico',
        'identification_type' => 'ci', 'identification' => '0912345678', 'active' => true]);
    $tax = Tax::query()->forceCreate(['company_id' => $company->id, 'name' => 'IVA 15%', 'percentage' => 15, 'sri_code' => '4', 'active' => true]);
    $product = Product::query()->forceCreate(['company_id' => $company->id, 'type' => 'service', 'name' => 'Servicio',
        'sku' => 'SERV', 'tax_id' => $tax->id, 'allow_fractional_quantity' => true, 'active' => true]);
    $method = PaymentMethod::query()->create(['company_id' => $company->id, 'name' => 'Transferencia', 'type' => 'bank_transfer',
        'sri_code' => '20', 'requires_reference' => true, 'affects_cash' => false, 'active' => true]);
    $user = User::query()->create(['company_id' => $company->id, 'name' => 'Administrador', 'email' => Str::uuid().'@example.test',
        'password' => bcrypt('test123456'), 'active' => true]);
    $role = Role::query()->firstOrCreate(['name' => 'admin'], ['active' => true]);
    $user->roles()->attach($role);
    $invoice = app(CreateInvoiceAction::class)->execute(['company_id' => $company->id, 'partner_id' => $partner->id,
        'currency' => 'USD', 'sale_condition' => 'cash', 'payment_method_id' => $method->id,
        'items' => [['product_id' => $product->id, 'tax_id' => $tax->id, 'description' => 'Servicio histórico', 'quantity' => '3', 'unit_price' => '10', 'discount' => '0']]]);
    $invoice->forceFill(['number' => '001-001-000000050', 'status' => 'authorized', 'sri_status' => 'authorized',
        'access_key' => app(InvoiceService::class)->generateAccessKey($invoice, '001', '001', '000000050'),
        'paid_amount' => $invoice->total, 'balance' => '0.00', 'payment_status' => 'paid'])->save();
    $invoice->update(['issued_snapshot' => app(InvoiceSnapshotService::class)->capture($invoice)]);
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($user), 'Idempotency-Key' => (string) Str::uuid()];

    return compact('company', 'partner', 'tax', 'product', 'method', 'user', 'invoice', 'headers');
}

function creditNotePayload(array $context): array
{
    return ['original_document_id' => $context['invoice']->id, 'kind' => 'return', 'reason' => 'Devolución parcial del servicio',
        'issue_now' => true, 'restock' => false, 'items' => [['document_item_id' => $context['invoice']->items->first()->id, 'quantity' => '1']]];
}
