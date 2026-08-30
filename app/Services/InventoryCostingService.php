<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DocumentItem;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class InventoryCostingService
{
    /** @param array<string, mixed> $context */
    public function receive(
        Product $product,
        int $quantity,
        mixed $unitCost,
        ?string $warehouseId = null,
        array $context = [],
    ): InventoryMovement {
        if ($quantity <= 0) {
            throw new RuntimeException('La cantidad recibida debe ser mayor a cero.');
        }

        return DB::transaction(function () use ($product, $quantity, $unitCost, $warehouseId, $context): InventoryMovement {
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = (int) $inventory->stock;
            $incomingCost = $this->cost($unitCost);
            $previousCost = $this->cost($inventory->average_unit_cost);
            $after = $before + $quantity;

            $weightedValue = $previousCost->multipliedBy($before)
                ->plus($incomingCost->multipliedBy($quantity));
            $average = $weightedValue->dividedBy($after, 6, RoundingMode::HalfUp);
            $estimated = (bool) ($context['cost_is_estimated'] ?? false);

            $this->updateInventoryCost($inventory, $after, $average, $estimated, $context);

            return $this->movement($product, $warehouseId, 'in', $quantity, $before, $after, $incomingCost, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'purchase_receipt',
                'cost_is_estimated' => $estimated,
            ]);
        });
    }

    /** @return array{movement: InventoryMovement, unit_cost: string, cost_total: string, estimated: bool} */
    public function issue(
        Product $product,
        int $quantity,
        ?string $warehouseId = null,
        array $context = [],
    ): array {
        if ($quantity <= 0) {
            throw new RuntimeException('La cantidad emitida debe ser mayor a cero.');
        }

        return DB::transaction(function () use ($product, $quantity, $warehouseId, $context): array {
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = (int) $inventory->stock;
            $after = $before - $quantity;
            if ($after < 0) {
                throw new RuntimeException("No hay stock suficiente para {$product->name}.");
            }

            [$average, $estimated] = $this->resolvedAverage($inventory, $product);
            $this->updateInventoryCost($inventory, $after, $average, $estimated, $context);
            $movement = $this->movement($product, $warehouseId, 'out', $quantity, $before, $after, $average, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'weighted_average',
                'cost_is_estimated' => $estimated,
            ]);

            return [
                'movement' => $movement,
                'unit_cost' => (string) $average->toScale(6, RoundingMode::HalfUp),
                'cost_total' => (string) $average->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp),
                'estimated' => $estimated,
            ];
        });
    }

    /** @param array<string, mixed> $context */
    public function adjust(
        Product $product,
        int $targetQuantity,
        mixed $unitCost = null,
        ?string $warehouseId = null,
        array $context = [],
    ): InventoryMovement {
        if ($targetQuantity < 0) {
            throw new RuntimeException('El inventario ajustado no puede ser negativo.');
        }

        return DB::transaction(function () use ($product, $targetQuantity, $unitCost, $warehouseId, $context): InventoryMovement {
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = (int) $inventory->stock;
            $delta = $targetQuantity - $before;
            [$currentAverage, $currentEstimated] = $this->resolvedAverage($inventory, $product);

            if ($delta > 0) {
                $provided = $unitCost !== null && $unitCost !== '';
                $adjustmentCost = $provided ? $this->cost($unitCost) : $currentAverage;
                $average = $currentAverage->multipliedBy($before)
                    ->plus($adjustmentCost->multipliedBy($delta))
                    ->dividedBy($targetQuantity, 6, RoundingMode::HalfUp);
                $movementCost = $adjustmentCost;
                $estimated = ! $provided || $currentEstimated;
            } else {
                $average = $currentAverage;
                $movementCost = $currentAverage;
                $estimated = $currentEstimated;
            }

            $this->updateInventoryCost($inventory, $targetQuantity, $average, $estimated, $context);

            return $this->movement($product, $warehouseId, 'adjustment', abs($delta), $before, $targetQuantity, $movementCost, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'manual_adjustment',
                'cost_is_estimated' => $estimated,
            ]);
        });
    }

    public function returnSaleItem(DocumentItem $item, int $quantity, ?string $warehouseId = null): InventoryMovement
    {
        $item->loadMissing('product');
        if (! $item->product || $item->product->type !== 'product') {
            throw new RuntimeException('La línea no corresponde a un producto inventariable.');
        }

        $hasSnapshot = $item->unit_cost_snapshot !== null;
        $unitCost = $hasSnapshot ? $item->unit_cost_snapshot : $item->product->latestCost?->cost ?? 0;

        return $this->receive($item->product, $quantity, $unitCost, $warehouseId, [
            'reason' => 'Devolución de venta',
            'reference_id' => $item->id,
            'reference_type' => DocumentItem::class,
            'cost_source' => $hasSnapshot ? 'sale_return_snapshot' : 'legacy_product_cost',
            'cost_is_estimated' => ! $hasSnapshot || (bool) $item->cost_snapshot_estimated,
        ]);
    }

    private function lockInventory(Product $product, ?string $warehouseId): Inventory
    {
        Product::query()->whereKey($product->getKey())->lockForUpdate()->firstOrFail();

        $inventory = Inventory::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->first();

        return $inventory ?? Inventory::query()->create([
            'id' => (string) Str::uuid(),
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'stock' => 0,
            'reserved_stock' => 0,
            'min_stock' => null,
            'average_unit_cost' => '0.000000',
            'inventory_value' => '0.00',
            'cost_is_estimated' => false,
        ]);
    }

    /** @return array{BigDecimal, bool} */
    private function resolvedAverage(Inventory $inventory, Product $product): array
    {
        $average = $this->cost($inventory->average_unit_cost);
        $estimated = (bool) $inventory->cost_is_estimated;

        if ($average->isZero() && (int) $inventory->stock > 0) {
            $product->loadMissing('latestCost');
            $average = $this->cost($product->latestCost?->cost ?? 0);
            $estimated = true;
        }

        return [$average, $estimated];
    }

    /** @param array<string, mixed> $context */
    private function updateInventoryCost(
        Inventory $inventory,
        int $stock,
        BigDecimal $average,
        bool $estimated,
        array $context,
    ): void {
        $reserved = (int) ($context['reserved_stock'] ?? $inventory->reserved_stock);
        if ($reserved > $stock) {
            throw new RuntimeException('El stock reservado no puede superar el stock total.');
        }

        $inventory->fill([
            'stock' => $stock,
            'reserved_stock' => $reserved,
            'min_stock' => array_key_exists('min_stock', $context) ? $context['min_stock'] : $inventory->min_stock,
            'average_unit_cost' => (string) $average->toScale(6, RoundingMode::HalfUp),
            'inventory_value' => (string) $average->multipliedBy($stock)->toScale(2, RoundingMode::HalfUp),
            'cost_is_estimated' => $estimated,
            'cost_calculated_at' => now(),
        ])->save();
    }

    /** @param array<string, mixed> $context */
    private function movement(
        Product $product,
        ?string $warehouseId,
        string $type,
        int $quantity,
        int $before,
        int $after,
        BigDecimal $unitCost,
        array $context,
    ): InventoryMovement {
        return InventoryMovement::query()->create([
            'id' => (string) Str::uuid(),
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'type' => $type,
            'quantity' => $quantity,
            'quantity_before' => $before,
            'quantity_after' => $after,
            'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
            'cost_total' => (string) $unitCost->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp),
            'cost_source' => $context['cost_source'] ?? 'weighted_average',
            'cost_is_estimated' => (bool) ($context['cost_is_estimated'] ?? false),
            'batch' => $context['batch'] ?? null,
            'reason' => $context['reason'] ?? null,
            'reference_id' => $context['reference_id'] ?? null,
            'reference_type' => $context['reference_type'] ?? null,
            'movement_date' => $context['movement_date'] ?? now(),
        ]);
    }

    private function cost(mixed $value): BigDecimal
    {
        $cost = BigDecimal::of((string) ($value ?? 0))->toScale(6, RoundingMode::HalfUp);
        if ($cost->isNegative()) {
            throw new RuntimeException('El costo unitario no puede ser negativo.');
        }

        return $cost;
    }
}
