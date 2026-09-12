<?php

use App\Models\Company;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\SerializedData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('serializes inventory summary for a product without throwing errors', function () {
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

    $warehouse = Warehouse::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Bodega principal',
        'active' => true,
    ]);

    $product = Product::create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Producto de prueba',
        'description' => null,
        'sku' => 'SKU-001',
        'barcode' => 'BAR-001',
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
        'warehouse_id' => $warehouse->id,
        'stock' => 10,
        'reserved_stock' => 2,
        'min_stock' => 3,
    ]);

    $payload = SerializedData::serializeInventoryData($product);

    expect($payload['summary']['stock'])->toBe('10.000000')
        ->and($payload['summary']['reserved_stock'])->toBe('2.000000')
        ->and($payload['summary']['available_stock'])->toBe('8.000000')
        ->and($payload['summary']['min_stock'])->toBe('3.000000')
        ->and($payload['summary']['rows'][0]['warehouse_name'])->toBe('Bodega principal');
});
