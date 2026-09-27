<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Inventory;
use App\Models\InventoryCount;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\InventoryCostingService;
use App\Support\ApiResponse;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class InventoryCountController extends Controller
{
    public function store(Request $request, InventoryCostingService $costing): JsonResponse
    {
        $companyId = (string) $request->user()?->company_id;
        $data = $request->validate([
            'warehouse_id' => ['required', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)->where('active', true)],
            'reason' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'uuid', 'distinct', Rule::exists('products', 'id')->where('company_id', $companyId)->where('active', true)],
            'lines.*.expected_stock' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'lines.*.counted_stock' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'lines.*.batch' => ['nullable', 'string', 'max:100'],
            'lines.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if (trim($data['reason']) === '') {
            throw ValidationException::withMessages(['reason' => 'Indica el motivo del conteo.']);
        }

        $result = DB::transaction(function () use ($data, $companyId, $request, $costing): array {
            $warehouseId = (string) $data['warehouse_id'];
            Warehouse::query()->whereKey($warehouseId)->where('active', true)->lockForUpdate()->firstOrFail();
            $products = Product::query()->whereIn('id', array_column($data['lines'], 'product_id'))
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $orderedLines = collect($data['lines'])->sortBy('product_id')->values();

            // Compare every snapshot before applying any change. The product locks serialize
            // this check with purchase, sale and manual inventory movements.
            foreach ($orderedLines as $line) {
                $product = $products->get($line['product_id']);
                if (! $product || ! $product->tracksInventory() || $product->track_serial_numbers) {
                    throw ValidationException::withMessages(['lines' => 'El conteo incluye un producto no inventariable.']);
                }
                $current = Inventory::query()->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouseId)->lockForUpdate()->first();
                $stock = BigDecimal::of((string) ($current?->stock ?? '0'));
                if (! $stock->isEqualTo(BigDecimal::of((string) $line['expected_stock']))) {
                    throw ValidationException::withMessages(['lines' => "El stock de {$product->name} cambió. Actualiza el conteo antes de guardar."]);
                }
                if (BigDecimal::of((string) $line['counted_stock'])->isLessThan(BigDecimal::of((string) ($current?->reserved_stock ?? '0')))) {
                    throw ValidationException::withMessages(['lines' => "El conteo de {$product->name} es menor que las unidades reservadas."]);
                }
            }

            $count = InventoryCount::query()->create([
                'company_id' => $companyId,
                'warehouse_id' => $warehouseId,
                'user_id' => (string) $request->user()->id,
                'reason' => trim($data['reason']),
                'lines' => [],
                'applied_at' => now(),
            ]);
            $applied = [];
            foreach ($orderedLines as $line) {
                $product = $products->get($line['product_id']);
                $before = BigDecimal::of((string) $line['expected_stock']);
                $after = BigDecimal::of((string) $line['counted_stock']);
                $movement = null;
                if (! $before->isEqualTo($after)) {
                    try {
                        $movement = $costing->adjust($product, (string) $after, null, $warehouseId, [
                            'batch' => $line['batch'] ?? null,
                            'expires_on' => $line['expires_on'] ?? null,
                            'reason' => 'Conteo móvil: '.trim($data['reason']),
                            'reference_id' => $count->id,
                            'reference_type' => InventoryCount::class,
                            'cost_source' => 'mobile_inventory_count',
                        ]);
                    } catch (RuntimeException $exception) {
                        throw ValidationException::withMessages(['lines' => $exception->getMessage()]);
                    }
                }
                $applied[] = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'expected_stock' => (string) $before,
                    'counted_stock' => (string) $after,
                    'batch' => $line['batch'] ?? null,
                    'expires_on' => $line['expires_on'] ?? null,
                    'movement_id' => $movement?->id,
                ];
            }
            $count->update(['lines' => $applied]);

            return ['id' => $count->id, 'warehouse_id' => $warehouseId, 'applied_at' => $count->applied_at?->toIso8601String(), 'lines' => $applied];
        });

        return ApiResponse::success('Conteo de inventario aplicado', $result, 201);
    }
}
