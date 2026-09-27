<?php

use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\Company;
use App\Models\Document;
use App\Models\Inventory;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('resume siete días de ventas POS, cajas activas y stock bajo', function (): void {
    [$company, $user, $warehouse] = mobileOverviewContext(['dashboard.view', 'cash.sessions.read', 'inventory.read']);
    $register = CashRegister::query()->create([
        'company_id' => $company->id, 'warehouse_id' => $warehouse->id,
        'name' => 'Caja principal', 'code' => 'MOV-01', 'active' => true,
    ]);
    CashSession::query()->create([
        'company_id' => $company->id, 'cash_register_id' => $register->id,
        'user_id' => $user->id, 'opened_by' => $user->id, 'status' => 'open',
        'opening_amount' => '10.00', 'opened_at' => now(),
    ]);
    $closingRegister = CashRegister::query()->create([
        'company_id' => $company->id, 'warehouse_id' => $warehouse->id,
        'name' => 'Caja de salida', 'code' => 'MOV-02', 'active' => true,
    ]);
    $secondCashier = User::query()->create([
        'company_id' => $company->id, 'name' => 'Otro cajero',
        'email' => Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'), 'active' => true,
    ]);
    CashSession::query()->create([
        'company_id' => $company->id, 'cash_register_id' => $closingRegister->id,
        'user_id' => $secondCashier->id, 'opened_by' => $secondCashier->id, 'status' => 'closing',
        'opening_amount' => '5.00', 'opened_at' => now()->subHour(),
        'closing_requested_by' => $user->id, 'counted_cash' => '7.00',
        'difference' => '2.00', 'closing_notes' => 'Moneda encontrada',
        'count_breakdown' => [['denomination' => 1, 'quantity' => 7]],
    ]);
    $product = Product::query()->create([
        'company_id' => $company->id, 'name' => 'Arroz', 'type' => 'product',
        'track_inventory' => true, 'active' => true,
    ]);
    Inventory::query()->create([
        'company_id' => $company->id, 'product_id' => $product->id,
        'warehouse_id' => $warehouse->id, 'stock' => '2',
        'reserved_stock' => '0', 'min_stock' => '5',
    ]);
    Document::query()->create([
        'company_id' => $company->id, 'type' => 'invoice', 'number' => 'MOB-001',
        'issue_date' => now()->toDateString(), 'status' => 'issued',
        'total' => '12.50', 'issued_at' => now(), 'is_pos' => true, 'pos_status' => 'completed',
    ]);
    Document::query()->create([
        'company_id' => $company->id, 'type' => 'invoice', 'number' => 'MOB-002',
        'issue_date' => now()->toDateString(), 'status' => 'cancelled',
        'total' => '100.00', 'issued_at' => now(), 'is_pos' => true, 'pos_status' => 'completed',
    ]);

    $response = $this->withHeaders(mobileOverviewHeaders($user))->getJson('/api/mobile/overview')
        ->assertOk()
        ->assertJsonPath('data.sales.today_total', '12.50')
        ->assertJsonPath('data.sales.seven_day_total', '12.50')
        ->assertJsonPath('data.sales.operations', 1)
        ->assertJsonCount(7, 'data.sales.series')
        ->assertJsonPath('data.cash.open_count', 1)
        ->assertJsonPath('data.cash.closing_count', 1)
        ->assertJsonPath('data.cash.rows.0.cashier', $user->name)
        ->assertJsonPath('data.low_stock.count', 1)
        ->assertJsonPath('data.low_stock.rows.0.product_name', 'Arroz');
    $closing = collect($response->json('data.cash.rows'))->firstWhere('status', 'closing');
    expect($closing['closing_requester'])->toBe($user->name)
        ->and($closing['closing_notes'])->toBe('Moneda encontrada')
        ->and($closing['count_breakdown'])->toHaveCount(1);
});

it('oculta ventas y cajas a quien solo puede consultar inventario', function (): void {
    [, $user] = mobileOverviewContext(['inventory.read']);

    $this->withHeaders(mobileOverviewHeaders($user))->getJson('/api/mobile/overview')
        ->assertOk()->assertJsonPath('data.sales', null)->assertJsonPath('data.cash', null)
        ->assertJsonStructure(['data' => ['low_stock' => ['count', 'rows']]]);
});

/** @param list<string> $permissions
 *  @return array{Company, User, Warehouse}
 */
function mobileOverviewContext(array $permissions): array
{
    $company = Company::query()->create([
        'name' => 'Empresa '.Str::random(6), 'trade_name' => 'Móvil',
        'ruc' => '179'.str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT),
        'email' => Str::lower(Str::random(8)).'@example.test',
        'address' => 'Quito', 'environment' => 'test', 'active' => true,
    ]);
    $user = User::query()->create([
        'company_id' => $company->id, 'name' => 'Supervisor',
        'email' => Str::lower(Str::random(8)).'@example.test',
        'password' => Hash::make('secret123'), 'active' => true,
    ]);
    $role = Role::query()->create(['name' => 'Supervisor '.Str::random(6), 'active' => true]);
    $grants = collect($permissions)->map(fn (string $name) => Permission::query()->firstOrCreate(
        ['name' => $name], ['description' => $name, 'active' => true],
    ));
    $role->permissions()->sync($grants->pluck('id')->all());
    $user->roles()->sync([$role->id]);
    $warehouse = Warehouse::query()->create([
        'company_id' => $company->id, 'name' => 'Principal', 'active' => true,
    ]);

    return [$company, $user, $warehouse];
}

/** @return array<string, string> */
function mobileOverviewHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}
