<?php

use App\Actions\IssueInvoiceAction;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('decreases product stock when an invoice is issued', function () {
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
        'active' => true,
        'default_discount_percent' => 0,
        'tax_id' => null,
        'tax_included' => false,
        'metadata' => [],
    ]);

    Inventory::create([
        'id' => (string) Str::uuid(),
        'product_id' => $product->id,
        'warehouse_id' => null,
        'stock' => 10,
        'reserved_stock' => 0,
        'min_stock' => 3,
    ]);

    $document = Document::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'type' => 'invoice',
        'partner_id' => null,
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
        'quantity' => 3,
        'unit_price' => 10,
        'discount' => 0,
        'subtotal' => 30,
    ]);

    $sriService = Mockery::mock(SriService::class);
    $sriService->shouldReceive('process')->andReturnUsing(fn ($document) => $document);

    $action = new IssueInvoiceAction(new InvoiceService(), $sriService);

    $action->execute($document->fresh(['items.product']));

    $inventory = Inventory::query()->where('product_id', $product->id)->first();
    $movement = InventoryMovement::query()->where('product_id', $product->id)->latest()->first();

    expect($inventory?->stock)->toBe(7)
        ->and($movement?->type)->toBe('out')
        ->and((float) $movement?->quantity)->toBe(3.0);
});
