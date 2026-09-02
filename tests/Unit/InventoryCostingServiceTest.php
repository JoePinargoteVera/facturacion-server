<?php

use App\Actions\CancelInvoiceAction;
use App\Actions\IssueInvoiceAction;
use App\Jobs\ProcessSriInvoice;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Partner;
use App\Models\Product;
use App\Models\ProductCost;
use App\Services\InventoryCostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(fn () => Queue::fake());

it('calcula promedio ponderado con entradas de costos distintos y conserva valor al vender', function (): void {
    [$product] = costingProduct();
    $service = app(InventoryCostingService::class);

    $service->receive($product, 10, '10.00');
    $service->receive($product, 10, '14.00');

    $inventory = Inventory::query()->where('product_id', $product->id)->firstOrFail();
    expect((float) $inventory->average_unit_cost)->toBe(12.0)
        ->and((float) $inventory->inventory_value)->toBe(240.0)
        ->and($inventory->stock)->toBe(20);

    $issued = $service->issue($product, 5);
    $inventory->refresh();

    expect($issued['unit_cost'])->toBe('12.000000')
        ->and($issued['cost_total'])->toBe('60.00')
        ->and((float) $issued['movement']->cost_total)->toBe(60.0)
        ->and($inventory->stock)->toBe(15)
        ->and((float) $inventory->average_unit_cost)->toBe(12.0)
        ->and((float) $inventory->inventory_value)->toBe(180.0);
});

it('congela el COGS de la venta aunque el promedio cambie y devuelve al costo original', function (): void {
    [$product, $company] = costingProduct();
    $service = app(InventoryCostingService::class);
    $service->receive($product, 10, '10.00');

    $document = costingInvoice($company, $product, 2);
    app(IssueInvoiceAction::class)->execute($document->fresh(['items.product']));

    $item = $document->items()->firstOrFail();
    expect((float) $item->unit_cost_snapshot)->toBe(10.0)
        ->and((float) $item->cost_total_snapshot)->toBe(20.0)
        ->and($item->cost_snapshot_source)->toBe('weighted_average')
        ->and($item->cost_snapshot_estimated)->toBeFalse();

    $service->receive($product, 10, '20.00');
    $item->refresh();
    expect((float) $item->unit_cost_snapshot)->toBe(10.0)
        ->and((float) $item->cost_total_snapshot)->toBe(20.0);

    $returned = $service->returnSaleItem($item, 1);
    expect((float) $returned->unit_cost)->toBe(10.0)
        ->and($returned->cost_source)->toBe('sale_return_snapshot')
        ->and($returned->cost_is_estimated)->toBeFalse();

    Queue::assertPushed(ProcessSriInvoice::class, 1);
});

it('recalcula ajustes de entrada y salida con redondeo decimal determinista', function (): void {
    [$product] = costingProduct();
    $service = app(InventoryCostingService::class);
    $service->receive($product, 10, '5.00');

    $increase = $service->adjust($product, 14, '9.00');
    $inventory = Inventory::query()->where('product_id', $product->id)->firstOrFail();

    expect((float) $increase->unit_cost)->toBe(9.0)
        ->and((float) $inventory->average_unit_cost)->toBe(6.142857)
        ->and((float) $inventory->inventory_value)->toBe(86.0);

    $decrease = $service->adjust($product, 7);
    $inventory->refresh();
    expect($decrease->quantity_before)->toBe(14)
        ->and($decrease->quantity_after)->toBe(7)
        ->and((float) $decrease->cost_total)->toBe(43.0)
        ->and((float) $inventory->inventory_value)->toBe(43.0);
});

it('etiqueta como estimado el costo histórico sin promedio disponible', function (): void {
    [$product] = costingProduct();
    ProductCost::query()->create([
        'id' => (string) Str::uuid(),
        'product_id' => $product->id,
        'cost' => '7.25',
        'effective_from' => now(),
    ]);
    Inventory::query()->create([
        'id' => (string) Str::uuid(),
        'product_id' => $product->id,
        'warehouse_id' => null,
        'stock' => 5,
        'reserved_stock' => 0,
        'average_unit_cost' => 0,
        'inventory_value' => 0,
    ]);

    $issued = app(InventoryCostingService::class)->issue($product, 1);
    expect($issued['unit_cost'])->toBe('7.250000')
        ->and($issued['estimated'])->toBeTrue()
        ->and($issued['movement']->cost_source)->toBe('weighted_average')
        ->and($issued['movement']->cost_is_estimated)->toBeTrue();
});

it('restaura inventario y valor una sola vez al cancelar una factura rechazada', function (): void {
    [$product, $company] = costingProduct();
    app(InventoryCostingService::class)->receive($product, 10, '10.00');
    $document = costingInvoice($company, $product, 2);

    app(IssueInvoiceAction::class)->execute($document->fresh(['items.product']));
    $document->refresh()->forceFill(['status' => 'rejected', 'sri_status' => 'rejected'])->save();

    app(IssueInvoiceAction::class)->execute($document->fresh(['items.product']));
    $inventory = Inventory::query()->where('product_id', $product->id)->firstOrFail();
    expect($inventory->stock)->toBe(8)
        ->and(InventoryMovement::query()->where('product_id', $product->id)->count())->toBe(2);

    $document->refresh()->forceFill(['status' => 'rejected', 'sri_status' => 'rejected'])->save();
    $cancelled = app(CancelInvoiceAction::class)->execute($document->fresh(), 'Comprobante rechazado sin reintento.', null);
    $inventory->refresh();

    expect($cancelled->status)->toBe('cancelled')
        ->and($cancelled->inventory_reversed_at)->not->toBeNull()
        ->and($inventory->stock)->toBe(10)
        ->and((float) $inventory->average_unit_cost)->toBe(10.0)
        ->and((float) $inventory->inventory_value)->toBe(100.0)
        ->and(InventoryMovement::query()->where('product_id', $product->id)->count())->toBe(3)
        ->and(InventoryMovement::query()->where('cost_source', 'sale_return_snapshot')->count())->toBe(1);
});

/** @return array{Product, Company} */
function costingProduct(): array
{
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa de costos',
        'trade_name' => 'Costos',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'phone' => '0999999999',
        'address' => 'Quito',
        'active' => true,
        'environment' => 'test',
    ]);

    $product = Product::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Producto costeado',
        'sku' => 'COST-'.Str::upper(Str::random(6)),
        'type' => 'product',
        'active' => true,
        'default_discount_percent' => 0,
        'tax_included' => false,
        'metadata' => [],
    ]);

    return [$product, $company];
}

function costingInvoice(Company $company, Product $product, int $quantity): Document
{
    $partner = Partner::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Cliente de prueba',
        'identification_type' => 'ci',
        'identification' => '0912345678',
        'active' => true,
    ]);

    $document = Document::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'invoice',
        'partner_id' => $partner->id,
        'number' => 'DRAFT-'.Str::upper(Str::random(6)),
        'issue_date' => now(),
        'currency' => 'USD',
        'status' => 'draft',
    ]);

    DocumentItem::query()->create([
        'id' => (string) Str::uuid(),
        'document_id' => $document->id,
        'product_id' => $product->id,
        'description' => $product->name,
        'quantity' => $quantity,
        'unit_price' => '20.00',
        'discount' => '0.00',
        'subtotal' => number_format($quantity * 20, 2, '.', ''),
    ]);

    return $document;
}
