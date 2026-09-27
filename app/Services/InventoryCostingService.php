<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Catalog\ProductQuantityPolicy;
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
    public function __construct(
        private readonly ProductQuantityPolicy $quantities,
        private readonly WarehouseSelectionService $warehouses,
        private readonly InventoryLotService $lots,
        private readonly BusinessNotificationService $notifications,
    ) {}

    /** @param array<string, mixed> $context */
    public function receive(
        Product $product,
        mixed $quantity,
        mixed $unitCost,
        ?string $warehouseId = null,
        array $context = [],
    ): InventoryMovement {
        $this->assertInventoryTracked($product);
        $quantity = $this->quantities->normalize($product, $quantity, 'La cantidad recibida');

        return DB::transaction(function () use ($product, $quantity, $unitCost, $warehouseId, $context): InventoryMovement {
            $warehouseId = $this->warehouses->resolveId((string) $product->company_id, $warehouseId);
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = BigDecimal::of((string) $inventory->stock)->toScale(ProductQuantityPolicy::SCALE);
            $incomingCost = $this->cost($unitCost);
            $previousCost = $this->cost($inventory->average_unit_cost);
            $after = $before->plus($quantity);

            $weightedValue = $previousCost->multipliedBy($before)
                ->plus($incomingCost->multipliedBy($quantity));
            $average = $weightedValue->dividedBy($after, 6, RoundingMode::HalfUp);
            $estimated = (bool) ($context['cost_is_estimated'] ?? false);

            $this->updateInventoryCost($inventory, $product, $after, $average, $estimated, $context);

            $movement = $this->movement($product, $warehouseId, 'in', $quantity, $before, $after, $incomingCost, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'purchase_receipt',
                'cost_is_estimated' => $estimated,
            ]);
            $this->lots->receive($product, $warehouseId, $quantity, $movement, $context);

            return $movement;
        });
    }

    /** @return array{movement: InventoryMovement, unit_cost: string, cost_total: string, estimated: bool} */
    public function issue(
        Product $product,
        mixed $quantity,
        ?string $warehouseId = null,
        array $context = [],
    ): array {
        return $this->withdraw($product, $quantity, $warehouseId, $context, 'out');
    }

    public function transfer(
        Product $product,
        mixed $quantity,
        string $sourceWarehouseId,
        string $destinationWarehouseId,
        ?string $reason = null,
    ): void {
        $this->assertInventoryTracked($product);

        DB::transaction(function () use ($product, $quantity, $sourceWarehouseId, $destinationWarehouseId, $reason): void {
            $referenceId = (string) Str::uuid();
            $context = [
                'reason' => $reason ?: 'Traspaso entre bodegas',
                'reference_id' => $referenceId,
                'reference_type' => 'warehouse_transfer',
                'allow_expired' => true,
            ];
            $out = $this->issue($product, $quantity, $sourceWarehouseId, $context);

            foreach ($out['lots'] ?: [['quantity' => (string) $quantity, 'batch' => null, 'expires_on' => null]] as $lot) {
                $this->receive($product, $lot['quantity'], $out['unit_cost'], $destinationWarehouseId, [
                    ...$context,
                    'batch' => $lot['batch'],
                    'expires_on' => $lot['expires_on'],
                    'cost_source' => 'warehouse_transfer',
                    'cost_is_estimated' => $out['estimated'],
                ]);
            }
        });
    }

    /** @return array{movement: InventoryMovement, unit_cost: string, cost_total: string, estimated: bool} */
    public function shrinkage(
        Product $product,
        mixed $quantity,
        ?string $warehouseId = null,
        array $context = [],
    ): array {
        $reason = trim((string) ($context['reason'] ?? ''));
        if ($reason === '') {
            throw new RuntimeException('La merma requiere un motivo.');
        }

        return $this->withdraw($product, $quantity, $warehouseId, [
            ...$context,
            'reason' => $reason,
            'allow_expired' => true,
            'cost_source' => $context['cost_source'] ?? 'weighted_average_shrinkage',
        ], 'shrinkage');
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{movement: InventoryMovement, unit_cost: string, cost_total: string, estimated: bool}
     */
    private function withdraw(
        Product $product,
        mixed $quantity,
        ?string $warehouseId,
        array $context,
        string $movementType,
    ): array {
        $this->assertInventoryTracked($product);
        $quantity = $this->quantities->normalize($product, $quantity, 'La cantidad emitida');

        return DB::transaction(function () use ($product, $quantity, $warehouseId, $context, $movementType): array {
            $warehouseId = $this->warehouses->resolveId((string) $product->company_id, $warehouseId);
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = BigDecimal::of((string) $inventory->stock)->toScale(ProductQuantityPolicy::SCALE);
            $after = $before->minus($quantity);
            if ($after->isNegative()) {
                throw new RuntimeException("No hay stock suficiente para {$product->name}.");
            }

            [$average, $estimated] = $this->resolvedAverage($inventory, $product);
            $this->updateInventoryCost($inventory, $product, $after, $average, $estimated, $context);
            $movement = $this->movement($product, $warehouseId, $movementType, $quantity, $before, $after, $average, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'weighted_average',
                'cost_is_estimated' => $estimated,
            ]);
            $lots = $this->lots->issue($product, $warehouseId, $quantity, $movement, $context);
            $minimum = BigDecimal::of((string) ($inventory->min_stock ?? 0));
            if ($minimum->isPositive() && $before->isGreaterThan($minimum)
                && $after->isLessThanOrEqualTo($minimum)) {
                $this->notifications->publish((string) $product->company_id, 'low_stock',
                    'Stock mínimo alcanzado',
                    "{$product->name}: quedan {$after} unidades en la bodega después del movimiento.",
                    "low_stock:{$movement->id}",
                    ['product_id' => $product->id, 'warehouse_id' => $warehouseId]);
            }

            return [
                'movement' => $movement,
                'unit_cost' => (string) $average->toScale(6, RoundingMode::HalfUp),
                'cost_total' => (string) $average->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp),
                'estimated' => $estimated,
                'lots' => $lots,
            ];
        });
    }

    /** @param array<string, mixed> $context */
    public function adjust(
        Product $product,
        mixed $targetQuantity,
        mixed $unitCost = null,
        ?string $warehouseId = null,
        array $context = [],
    ): InventoryMovement {
        $this->assertInventoryTracked($product);
        $targetQuantity = $this->quantities->normalizeNonNegative($product, $targetQuantity, 'El inventario ajustado');

        return DB::transaction(function () use ($product, $targetQuantity, $unitCost, $warehouseId, $context): InventoryMovement {
            $warehouseId = $this->warehouses->resolveId((string) $product->company_id, $warehouseId);
            $inventory = $this->lockInventory($product, $warehouseId);
            $before = BigDecimal::of((string) $inventory->stock)->toScale(ProductQuantityPolicy::SCALE);
            $delta = $targetQuantity->minus($before);
            [$currentAverage, $currentEstimated] = $this->resolvedAverage($inventory, $product);

            if ($delta->isPositive()) {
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

            $this->updateInventoryCost($inventory, $product, $targetQuantity, $average, $estimated, $context);

            $movement = $this->movement($product, $warehouseId, 'adjustment', $delta->abs(), $before, $targetQuantity, $movementCost, [
                ...$context,
                'cost_source' => $context['cost_source'] ?? 'manual_adjustment',
                'cost_is_estimated' => $estimated,
            ]);
            if ($delta->isPositive()) {
                $this->lots->receive($product, $warehouseId, $delta, $movement, $context);
            } elseif ($delta->isNegative()) {
                $this->lots->issue($product, $warehouseId, $delta->abs(), $movement, [
                    ...$context, 'allow_expired' => true,
                ]);
            }

            return $movement;
        });
    }

    public function returnSaleItem(DocumentItem $item, mixed $quantity, ?string $warehouseId = null): InventoryMovement
    {
        $item->loadMissing('product');
        if (! $item->product || ! $item->product->tracksInventory()) {
            throw new RuntimeException('La línea no corresponde a un producto inventariable.');
        }

        $hasSnapshot = $item->unit_cost_snapshot !== null;
        $unitCost = $hasSnapshot ? $item->unit_cost_snapshot : $item->product->latestCost?->cost ?? 0;

        $context = [
            'reason' => 'Devolución de venta',
            'reference_id' => $item->id,
            'reference_type' => DocumentItem::class,
            'cost_source' => $hasSnapshot ? 'sale_return_snapshot' : 'legacy_product_cost',
            'cost_is_estimated' => ! $hasSnapshot || (bool) $item->cost_snapshot_estimated,
            'allow_expired' => true,
        ];
        $allocations = $item->product->track_batches
            ? $this->lots->saleReturnAllocations($item, $this->quantities->normalize($item->product, $quantity))
            : [['quantity' => (string) $quantity, 'batch' => null, 'expires_on' => null]];
        $movement = null;
        foreach ($allocations as $lot) {
            $movement = $this->receive($item->product, $lot['quantity'], $unitCost, $warehouseId, [
                ...$context, 'batch' => $lot['batch'], 'expires_on' => $lot['expires_on'],
            ]);
        }

        return $movement;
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
            'min_stock' => $product->minimum_stock ?? 0,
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

        if ($average->isZero() && BigDecimal::of((string) $inventory->stock)->isPositive()) {
            $product->loadMissing('latestCost');
            $average = $this->cost($product->latestCost?->cost ?? 0);
            $estimated = true;
        }

        return [$average, $estimated];
    }

    /** @param array<string, mixed> $context */
    private function updateInventoryCost(
        Inventory $inventory,
        Product $product,
        BigDecimal $stock,
        BigDecimal $average,
        bool $estimated,
        array $context,
    ): void {
        $reserved = $this->quantities->normalizeNonNegative(
            $product,
            $context['reserved_stock'] ?? $inventory->reserved_stock,
            'El stock reservado',
        );
        if ($reserved->isGreaterThan($stock)) {
            throw new RuntimeException('El stock reservado no puede superar el stock total.');
        }

        $inventory->fill([
            'stock' => (string) $stock,
            'reserved_stock' => (string) $reserved,
            'min_stock' => $this->minimumStock($inventory, $product, $context),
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
        BigDecimal $quantity,
        BigDecimal $before,
        BigDecimal $after,
        BigDecimal $unitCost,
        array $context,
    ): InventoryMovement {
        return InventoryMovement::query()->create([
            'id' => (string) Str::uuid(),
            'product_id' => $product->id,
            'warehouse_id' => $warehouseId,
            'type' => $type,
            'quantity' => (string) $quantity,
            'quantity_before' => (string) $before,
            'quantity_after' => (string) $after,
            'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
            'cost_total' => (string) $unitCost->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp),
            'cost_source' => $context['cost_source'] ?? 'weighted_average',
            'cost_is_estimated' => (bool) ($context['cost_is_estimated'] ?? false),
            'batch' => $context['batch'] ?? null,
            'reason' => $context['reason'] ?? null,
            'reference_id' => $context['reference_id'] ?? null,
            'reference_type' => $context['reference_type'] ?? null,
            'production_order_id' => $context['production_order_id'] ?? null,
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

    /** @param array<string, mixed> $context */
    private function minimumStock(Inventory $inventory, Product $product, array $context): ?string
    {
        if (! array_key_exists('min_stock', $context)) {
            return $inventory->min_stock;
        }

        if ($context['min_stock'] === null || $context['min_stock'] === '') {
            return null;
        }

        return (string) $this->quantities->normalizeNonNegative(
            $product,
            $context['min_stock'],
            'El stock mínimo',
        );
    }

    private function assertInventoryTracked(Product $product): void
    {
        if (! $product->tracksInventory()) {
            throw new RuntimeException("{$product->name} no controla inventario.");
        }
    }
}
