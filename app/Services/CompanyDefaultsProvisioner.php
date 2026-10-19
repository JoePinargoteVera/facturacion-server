<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Company;
use App\Models\PaymentMethod;
use App\Models\Tax;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;

final class CompanyDefaultsProvisioner
{
    public function __construct(private readonly CompanyCodeGenerator $codes) {}

    public function ensureFor(Company $company): void
    {
        DB::transaction(function () use ($company): void {
            $warehouse = Warehouse::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereRaw('LOWER(name) = ?', ['bodega principal'])
                ->oldest()
                ->first();
            $warehouse ??= new Warehouse(['company_id' => $company->id, 'name' => 'Bodega principal']);

            $hasAnotherDefault = Warehouse::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->when($warehouse->exists, fn ($query) => $query->where('id', '!=', $warehouse->id))
                ->where('is_default', true)
                ->exists();

            $warehouse->forceFill([
                'location' => $warehouse->location ?: $company->address,
                'active' => true,
                'is_default' => ! $hasAnotherDefault,
            ])->save();

            $cashRegister = CashRegister::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->whereRaw('LOWER(name) = ?', ['caja principal'])
                ->oldest()
                ->first();

            if ($cashRegister === null) {
                CashRegister::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'warehouse_id' => $warehouse->id,
                    'name' => 'Caja principal',
                    'code' => $this->codes->cashRegister((string) $company->id),
                    'active' => true,
                ]);
            } elseif ($cashRegister->warehouse_id === null) {
                $cashRegister->forceFill(['warehouse_id' => $warehouse->id])->save();
            }

            $tax = Tax::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('sri_code', '4')
                ->where('percentage', 15)
                ->oldest()
                ->first();
            $tax ??= new Tax(['company_id' => $company->id, 'name' => 'IVA 15%']);
            $tax->forceFill(['percentage' => 15, 'sri_code' => '4', 'active' => true])->save();

            if (! PaymentMethod::withoutGlobalScopes()->where('company_id', $company->id)->exists()) {
                PaymentMethod::withoutGlobalScopes()->create([
                    'company_id' => $company->id,
                    'name' => 'Efectivo',
                    'sri_code' => '01',
                    'active' => true,
                    'type' => 'cash',
                    'affects_cash' => true,
                    'requires_reference' => false,
                ]);
            }
        });
    }
}
