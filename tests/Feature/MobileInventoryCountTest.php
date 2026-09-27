<?php

use App\Models\Company;
use App\Models\Inventory;
use App\Models\InventoryCount;
use App\Models\InventoryMovement;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryCostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('aplica un conteo físico con trazabilidad e idempotencia', function (): void {
    [$headers, $warehouse, $product] = mobileCountContext();
    app(InventoryCostingService::class)->receive($product, '5', '2.00', $warehouse->id);
    $payload = [
        'warehouse_id' => $warehouse->id,
        'reason' => 'Inventario semanal',
        'lines' => [['product_id' => $product->id, 'expected_stock' => '5', 'counted_stock' => '3']],
    ];
    $headers['Idempotency-Key'] = (string) Str::uuid();

    $first = $this->withHeaders($headers)->postJson('/api/inventory/counts', $payload)
        ->assertCreated()->assertJsonPath('data.lines.0.counted_stock', '3');
    $this->withHeaders($headers)->postJson('/api/inventory/counts', $payload)
        ->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));

    expect(Inventory::query()->where('product_id', $product->id)->value('stock'))->toBe('3.000000')
        ->and(InventoryCount::query()->count())->toBe(1)
        ->and(InventoryMovement::query()->where('reference_id', $first->json('data.id'))->count())->toBe(1);
});

it('rechaza todo el conteo si una cantidad observada quedó desactualizada', function (): void {
    [$headers, $warehouse, $firstProduct, $secondProduct] = mobileCountContext();
    app(InventoryCostingService::class)->receive($firstProduct, '5', '2.00', $warehouse->id);
    app(InventoryCostingService::class)->receive($secondProduct, '4', '1.00', $warehouse->id);
    $headers['Idempotency-Key'] = (string) Str::uuid();

    $this->withHeaders($headers)->postJson('/api/inventory/counts', [
        'warehouse_id' => $warehouse->id,
        'reason' => 'Conteo parcial',
        'lines' => [
            ['product_id' => $firstProduct->id, 'expected_stock' => '5', 'counted_stock' => '3'],
            ['product_id' => $secondProduct->id, 'expected_stock' => '3', 'counted_stock' => '2'],
        ],
    ])->assertUnprocessable();

    expect(Inventory::query()->where('product_id', $firstProduct->id)->value('stock'))->toBe('5.000000')
        ->and(InventoryCount::query()->count())->toBe(0);
});

it('exige lote y vencimiento al aumentar un producto trazable', function (): void {
    [$headers, $warehouse, $product] = mobileCountContext();
    $product->update(['track_batches' => true, 'track_expiration' => true]);
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $payload = [
        'warehouse_id' => $warehouse->id,
        'reason' => 'Hallazgo en estante',
        'lines' => [['product_id' => $product->id, 'expected_stock' => '0', 'counted_stock' => '2']],
    ];

    $this->withHeaders($headers)->postJson('/api/inventory/counts', $payload)->assertUnprocessable();
    expect(InventoryCount::query()->count())->toBe(0);

    $payload['lines'][0]['batch'] = 'L-2026-01';
    $payload['lines'][0]['expires_on'] = now()->addYear()->toDateString();
    $headers['Idempotency-Key'] = (string) Str::uuid();
    $this->withHeaders($headers)->postJson('/api/inventory/counts', $payload)->assertCreated();
    expect(Inventory::query()->where('product_id', $product->id)->value('stock'))->toBe('2.000000');
});

/** @return array{array<string, string>, Warehouse, Product, Product} */
function mobileCountContext(): array
{
    $company = Company::query()->create([
        'name' => 'Empresa conteo', 'trade_name' => 'Conteo',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito', 'environment' => 'test', 'active' => true,
    ]);
    $user = User::query()->create([
        'company_id' => $company->id, 'name' => 'Contador',
        'email' => Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $role = Role::query()->create(['name' => 'Contadores '.Str::random(6), 'active' => true]);
    $permissions = collect(['inventory.read', 'inventory.adjust'])->map(fn (string $name) => Permission::query()->firstOrCreate(
        ['name' => $name], ['description' => $name, 'active' => true],
    ));
    $role->permissions()->sync($permissions->pluck('id')->all());
    $user->roles()->sync([$role->id]);
    $warehouse = Warehouse::query()->create(['company_id' => $company->id, 'name' => 'Principal', 'active' => true]);
    $products = collect(['Arroz', 'Aceite'])->map(fn (string $name) => Product::query()->create([
        'company_id' => $company->id, 'name' => $name, 'type' => 'product',
        'track_inventory' => true, 'active' => true,
    ]));

    return [['Authorization' => 'Bearer '.JWTAuth::fromUser($user)], $warehouse, $products[0], $products[1]];
}
