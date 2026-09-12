<?php

use App\Actions\IssueInvoiceAction;
use App\Jobs\ProcessSriInvoice;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(fn () => Queue::fake());

it('decreases product stock only once when an invoice is issued repeatedly', function () {
    $company = Company::create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa de prueba',
        'trade_name' => 'Empresa de prueba',
        'ruc' => '1799999999001',
        'email' => 'test@example.com',
        'phone' => '0999999999',
        'address' => 'Quito',
        'active' => true,
        'environment' => 'test',
    ]);

    $product = Product::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Producto vendido',
        'description' => null,
        'sku' => 'SKU-VENTA',
        'barcode' => 'BAR-VENTA',
        'category_id' => null,
        'type' => 'product',
        'allow_fractional_quantity' => true,
        'active' => true,
        'default_discount_percent' => 0,
        'tax_id' => null,
        'tax_included' => false,
        'metadata' => [],
    ]);

    $warehouse = Warehouse::query()->create([
        'company_id' => $company->id,
        'name' => 'Bodega principal',
        'active' => true,
        'is_default' => true,
    ]);

    Inventory::create([
        'id' => (string) Str::uuid(),
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'stock' => 10,
        'reserved_stock' => 0,
        'min_stock' => 3,
    ]);

    $partner = Partner::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'customer',
        'name' => 'Cliente de prueba',
        'identification_type' => 'ci',
        'identification' => '0912345678',
        'active' => true,
    ]);

    $document = Document::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'invoice',
        'partner_id' => $partner->id,
        'number' => 'DRAFT-001',
        'issue_date' => now(),
        'currency' => 'USD',
        'status' => 'draft',
    ]);

    DocumentItem::create([
        'id' => (string) Str::uuid(),
        'document_id' => $document->id,
        'product_id' => $product->id,
        'tax_id' => null,
        'description' => 'Producto vendido',
        'quantity' => '3.125',
        'unit_price' => 10,
        'discount' => 0,
        'subtotal' => '31.25',
    ]);

    $action = app(IssueInvoiceAction::class);

    $action->execute($document->fresh(['items.product']));
    $action->execute($document->fresh(['items.product']));

    $inventory = Inventory::query()->where('product_id', $product->id)->first();
    $movement = InventoryMovement::query()->where('product_id', $product->id)->latest()->first();

    expect((float) $inventory?->stock)->toBe(6.875)
        ->and($movement?->type)->toBe('out')
        ->and((float) $movement?->quantity)->toBe(3.125)
        ->and((float) $movement?->unit_cost)->toBe(0.0)
        ->and(InventoryMovement::query()->where('reference_id', $document->id)->count())->toBe(1)
        ->and($document->fresh()->inventory_applied_at)->not->toBeNull()
        ->and($document->items()->first()?->cost_snapshot_at)->not->toBeNull();

    Queue::assertPushed(ProcessSriInvoice::class, 1);
    Queue::assertPushed(ProcessSriInvoice::class, fn (ProcessSriInvoice $job): bool => $job->afterCommit === true);
});
