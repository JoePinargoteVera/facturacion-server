<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class WarehouseSelectionService
{
    public function resolveId(string $companyId, ?string $warehouseId): string
    {
        $warehouse = Warehouse::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->when(
                $warehouseId !== null && $warehouseId !== '',
                fn ($query) => $query->whereKey($warehouseId),
                fn ($query) => $query->orderByDesc('is_default')->orderBy('created_at')->orderBy('id'),
            )
            ->first();

        if (! $warehouse) {
            throw new RuntimeException(
                $warehouseId
                    ? 'La bodega seleccionada no existe, está inactiva o pertenece a otra empresa.'
                    : 'Configura una bodega activa antes de operar inventario.',
            );
        }

        if (! $warehouse->is_default && ($warehouseId === null || $warehouseId === '')) {
            DB::transaction(function () use ($warehouse, $companyId): void {
                Warehouse::query()->where('company_id', $companyId)->lockForUpdate()->get();
                if (! Warehouse::query()->where('company_id', $companyId)->where('is_default', true)->where('active', true)->exists()) {
                    Warehouse::query()->where('company_id', $companyId)->where('is_default', true)->update(['is_default' => false]);
                    $warehouse->forceFill(['is_default' => true])->save();
                }
            });
        }

        return (string) $warehouse->id;
    }
}
