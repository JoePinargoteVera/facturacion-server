<?php

use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('asigna SKU del nombre consecutivos por empresa cuando no se indica uno', function (): void {
    [$company, $headers] = genericCatalogIdentity();
    Product::query()->forceCreate([
        'company_id' => $company->id, 'name' => 'Café molido', 'sku' => 'CAFE-MOLIDO-007',
        'type' => 'product', 'active' => true,
    ]);

    $lastProductId = null;
    foreach (['CAFE-MOLIDO-008', 'CAFE-MOLIDO-009'] as $expected) {
        $lastProductId = $this->withHeaders($headers)->postJson('/api/products', [
            'name' => 'Café molido',
            'type' => 'product',
            'track_inventory' => false,
        ])->assertCreated()->assertJsonPath('data.sku', $expected)->json('data.id');
    }

    Product::query()->whereKey($lastProductId)->delete();
    $this->withHeaders($headers)->postJson('/api/products', [
        'name' => 'Café molido',
        'type' => 'product',
        'track_inventory' => false,
    ])->assertCreated()->assertJsonPath('data.sku', 'CAFE-MOLIDO-009');
});

it('busca el catalogo por servidor y resuelve codigos exactos dentro del tenant', function (): void {
    [$company, $headers] = genericCatalogIdentity();
    $otherCompany = genericCatalogCompany('Otra empresa');
    $barcode = '7501234567890';

    Product::query()->forceCreate([
        'company_id' => $otherCompany->id,
        'name' => 'Producto de otro tenant',
        'sku' => 'OTHER-001',
        'barcode' => $barcode,
        'type' => 'product',
        'active' => true,
    ]);

    $created = $this->withHeaders($headers)->postJson('/api/products', [
        'name' => 'Arroz por peso',
        'sku' => ' arroz-kg ',
        'barcode' => $barcode,
        'type' => 'product',
        'base_unit_id' => '00000000-0000-0000-0000-000000000002',
        'track_inventory' => true,
        'minimum_stock' => 0,
        'allow_fractional_quantity' => true,
        'price' => '1.234567',
    ])->assertCreated()
        ->assertJsonPath('data.sku', 'ARROZ-KG')
        ->assertJsonPath('data.base_unit.symbol', 'kg')
        ->assertJsonPath('data.allow_fractional_quantity', true);

    $productId = (string) $created->json('data.id');
    $this->withHeaders($headers)
        ->getJson("/api/products/by-barcode/{$barcode}")
        ->assertOk()
        ->assertJsonPath('data.id', $productId)
        ->assertJsonPath('data.available_stock', '0.000000');

    $this->withHeaders($headers)
        ->getJson('/api/products/search?search=arroz&limit=10')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $productId);

    $this->withHeaders($headers)->postJson('/api/products', [
        'name' => 'Duplicado',
        'barcode' => $barcode,
        'type' => 'product',
        'track_inventory' => true,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['barcode'], 'error');

    expect(Product::query()->withoutGlobalScopes()->where('company_id', $company->id)->count())->toBe(1);
});

it('administra hasta cinco imagenes por producto', function (): void {
    Storage::fake('public');
    [$company, $headers] = genericCatalogIdentity();
    $product = Product::query()->create([
        'company_id' => $company->id,
        'name' => 'Producto ilustrado',
        'type' => 'product',
        'active' => true,
    ]);

    foreach (range(1, 5) as $index) {
        $this->withHeaders($headers)->post("/api/products/{$product->id}/images", [
            'image' => UploadedFile::fake()->image("product-{$index}.jpg"),
        ])->assertCreated()->assertJsonPath('data.is_primary', $index === 1);
    }

    $this->withHeaders($headers)->post("/api/products/{$product->id}/images", [
        'image' => UploadedFile::fake()->image('sixth.jpg'),
    ])->assertUnprocessable()->assertJsonValidationErrors(['image'], 'error');

    expect($product->images()->count())->toBe(5);
});

it('crea un producto con su foto en una sola solicitud', function (): void {
    Storage::fake('public');
    [$company, $headers] = genericCatalogIdentity();

    $response = $this->withHeaders($headers)->post('/api/products', [
        'name' => 'Producto con foto',
        'type' => 'product',
        'track_inventory' => '1',
        'minimum_stock' => '2',
        'image' => UploadedFile::fake()->image('producto.jpg'),
    ])->assertCreated()->assertJsonCount(1, 'data.images');

    $product = Product::query()->where('company_id', $company->id)->findOrFail($response->json('data.id'));
    expect($product->images()->count())->toBe(1);
    Storage::disk('public')->assertExists($product->images()->firstOrFail()->path);
});

it('pagina la búsqueda de productos para el selector móvil', function (): void {
    [$company, $headers] = genericCatalogIdentity();
    foreach (['Producto Alfa', 'Producto Beta'] as $name) {
        Product::query()->create(['company_id' => $company->id, 'name' => $name, 'type' => 'product', 'active' => true]);
    }

    $this->withHeaders($headers)->getJson('/api/products/search?limit=1&page=2')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Producto Beta');
});

/** @return array{Company, array<string, string>} */
function genericCatalogIdentity(): array
{
    $company = genericCatalogCompany('Catálogo genérico');
    $user = User::query()->create([
        'id' => (string) Str::uuid(),
        'company_id' => $company->id,
        'name' => 'Catalogador',
        'email' => 'catalogo.'.Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'),
        'active' => true,
    ]);
    $permissions = collect(['products.read', 'products.create', 'products.update'])->map(fn (string $name) => Permission::query()->firstOrCreate(
        ['name' => $name],
        ['id' => (string) Str::uuid(), 'description' => $name, 'active' => true],
    ));
    $role = Role::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Catálogo '.Str::lower(Str::random(6)),
        'active' => true,
    ]);
    $role->permissions()->sync($permissions->pluck('id')->all());
    $user->roles()->sync([$role->id]);

    return [$company, ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)]];
}

function genericCatalogCompany(string $name): Company
{
    return Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => $name,
        'trade_name' => $name,
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito',
        'environment' => 'test',
        'active' => true,
    ]);
}
