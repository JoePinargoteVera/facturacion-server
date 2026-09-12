<?php

use App\Models\Company;
use App\Models\Inventory;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\InventoryCostingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('resuelve una bodega predeterminada y nunca crea inventario sin bodega', function (): void {
    [$company, $product] = warehouseInvariantProduct();
    $warehouse = Warehouse::query()->create([
        'company_id' => $company->id,
        'name' => 'Principal',
        'active' => true,
    ]);

    app(InventoryCostingService::class)->receive($product, '2', '4.50');

    expect(Inventory::query()->where('product_id', $product->id)->value('warehouse_id'))->toBe($warehouse->id)
        ->and($warehouse->fresh()->is_default)->toBeTrue()
        ->and(Inventory::query()->where('product_id', $product->id)->whereNull('warehouse_id')->exists())->toBeFalse();
});

it('rechaza inventario cuando la empresa no tiene una bodega activa', function (): void {
    [, $product] = warehouseInvariantProduct();

    app(InventoryCostingService::class)->receive($product, '1', '1.00');
})->throws(RuntimeException::class, 'Configura una bodega activa');

it('protege en base de datos una sola bodega predeterminada por empresa', function (): void {
    [$company] = warehouseInvariantProduct();
    Warehouse::query()->create(['company_id' => $company->id, 'name' => 'Uno', 'active' => true, 'is_default' => true]);

    Warehouse::query()->create(['company_id' => $company->id, 'name' => 'Dos', 'active' => true, 'is_default' => true]);
})->throws(QueryException::class);

/** @return array{Company, Product} */
function warehouseInvariantProduct(): array
{
    $company = Company::query()->create([
        'name' => 'Empresa '.Str::random(6),
        'trade_name' => 'Pruebas',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(10)).'@example.test',
        'phone' => '0999999999',
        'address' => 'Quito',
        'active' => true,
        'environment' => 'test',
    ]);
    $product = Product::query()->create([
        'company_id' => $company->id,
        'name' => 'Producto',
        'sku' => 'WH-'.Str::upper(Str::random(8)),
        'type' => 'product',
        'track_inventory' => true,
        'active' => true,
        'metadata' => [],
    ]);

    return [$company, $product];
}
