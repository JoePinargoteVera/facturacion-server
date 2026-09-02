<?php

use App\Actions\Billing\CreateTaxAction;
use App\Actions\Tax\UpdateTaxAction;
use App\Models\Company;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('persists the requested tax status when creating and updating a tax', function (): void {
    $company = Company::query()->create([
        'id' => (string) Str::uuid(),
        'name' => 'Empresa de prueba',
        'ruc' => '1790012345001',
        'environment' => 'test',
    ]);

    $tax = app(TenantContext::class)->run(
        (string) $company->id,
        fn () => app(CreateTaxAction::class)->execute([
            'company_id' => (string) $company->id,
            'name' => 'IVA cero',
            'percentage' => 0,
            'sri_code' => '0',
            'active' => false,
        ]),
    );

    expect($tax->active)->toBeFalse()
        ->and($tax->fresh()?->active)->toBeFalse();

    $updated = app(TenantContext::class)->run(
        (string) $company->id,
        fn () => app(UpdateTaxAction::class)->execute($tax, ['active' => true]),
    );

    expect($updated->active)->toBeTrue()
        ->and($updated->fresh()?->active)->toBeTrue();
});
