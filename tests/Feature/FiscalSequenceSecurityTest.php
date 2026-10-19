<?php

use App\Models\Company;
use App\Models\Role;
use App\Models\Sequence;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

it('requires the signed-in administrator password and never lowers a fiscal sequence', function (): void {
    $company = Company::query()->create([
        'name' => 'Empresa fiscal', 'ruc' => '1791234567001', 'environment' => 'prod', 'active' => true,
    ]);
    $admin = User::query()->create([
        'company_id' => $company->id, 'name' => 'Administrador',
        'email' => 'admin-sequence@example.test', 'password' => 'secret123', 'active' => true,
    ]);
    $role = Role::query()->create(['name' => 'Admin', 'active' => true, 'is_system' => true]);
    $admin->roles()->attach($role);
    $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($admin)];
    $payload = [
        'document_type' => 'invoice', 'establishment' => '001',
        'emission_point' => '001', 'current_number' => 157,
    ];

    $this->withHeaders($headers)->postJson('/api/setup/sequences', [
        ...$payload, 'admin_password' => 'wrong',
    ])->assertUnprocessable();
    expect(Sequence::query()->count())->toBe(0);

    $seller = User::query()->create([
        'company_id' => $company->id, 'name' => 'Facturador',
        'email' => 'seller-sequence@example.test', 'password' => 'secret123', 'active' => true,
    ]);
    $this->withHeaders(['Authorization' => 'Bearer '.JWTAuth::fromUser($seller)])
        ->postJson('/api/setup/sequences', [
            ...$payload, 'admin_password' => 'secret123',
        ])->assertForbidden();
    expect(Sequence::query()->count())->toBe(0);

    $this->withHeaders($headers)->postJson('/api/setup/sequences', [
        ...$payload, 'admin_password' => 'secret123',
    ])->assertCreated()->assertJsonPath('data.current_number', 157);

    expect(app(InvoiceService::class)->reserveInvoiceNumberData((string) $company->id)['sequential'])
        ->toBe('000000158');

    $this->withHeaders($headers)->postJson('/api/setup/sequences', [
        ...$payload, 'current_number' => 100, 'admin_password' => 'secret123',
    ])->assertUnprocessable();
    expect((int) Sequence::query()->firstOrFail()->current_number)->toBe(158);

    $this->withHeaders($headers)->postJson('/api/setup/sequences', [
        ...$payload, 'emission_point' => '002', 'current_number' => 75, 'admin_password' => 'secret123',
    ])->assertCreated()->assertJsonPath('data.active', true);
    expect(Sequence::query()->count())->toBe(2)
        ->and((int) Sequence::query()->where('emission_point', '001')->value('current_number'))->toBe(158);
    $next = app(InvoiceService::class)->reserveInvoiceNumberData((string) $company->id);
    expect($next['emission_point'])->toBe('002')
        ->and($next['sequential'])->toBe('000000076');
});

it('blocks production invoice numbering until the fiscal series is configured', function (): void {
    $company = Company::query()->create([
        'name' => 'Empresa nueva', 'ruc' => '1791234567002', 'environment' => 'prod', 'active' => true,
    ]);

    expect(fn () => app(InvoiceService::class)->reserveInvoiceNumberData((string) $company->id))
        ->toThrow(RuntimeException::class);
    expect(Sequence::query()->count())->toBe(0);
});

it('blocks destructive database commands whenever the target is not SQLite in memory', function (): void {
    $event = new CommandStarting('migrate:fresh', new ArrayInput([]), new BufferedOutput());
    $original = config('database.default');
    try {
        config()->set('database.default', 'pgsql');
        expect(fn () => Event::dispatch($event))->toThrow(RuntimeException::class);
    } finally {
        config()->set('database.default', $original);
    }

    $explicitDatabase = new CommandStarting(
        'migrate:refresh',
        new StringInput('--database=pgsql'),
        new BufferedOutput()
    );
    expect(fn () => Event::dispatch($explicitDatabase))->toThrow(RuntimeException::class);
});
