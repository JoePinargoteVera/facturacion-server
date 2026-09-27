<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Models\Product;
use App\Models\ProductionOrder;
use App\Services\InventoryCostingService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class CompleteProductionOrderAction
{
    public function __construct(private readonly InventoryCostingService $inventory) {}

    /** @param array{warehouse_id?: string|null, quantity: numeric-string|float|int, outputs: array<int, array{product_id: string, quantity: numeric-string|float|int}>} $data */
    public function execute(ProductionOrder $order, array $data, string $userId): ProductionOrder
    {
        return DB::transaction(function () use ($order, $data, $userId): ProductionOrder {
            $order = ProductionOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->status !== 'in_progress') {
                throw new RuntimeException('Solo se pueden completar órdenes en proceso.');
            }

            $origin = $order->product()->with('category')->firstOrFail();
            $quantity = BigDecimal::of((string) $data['quantity']);
            $outputs = collect($data['outputs']);
            if ($outputs->isEmpty()) {
                throw new RuntimeException('Debe registrar al menos un producto resultante.');
            }
            if ($quantity->isGreaterThan((string) $order->available_quantity)) {
                throw new RuntimeException('La cantidad supera la cantidad de la orden.');
            }

            $products = Product::query()->whereIn('id', $outputs->pluck('product_id'))->with(['category', 'latestPrice'])->get()->keyBy('id');
            $totalOutput = BigDecimal::zero();
            $weightedValue = BigDecimal::zero();
            foreach ($outputs as $line) {
                $product = $products->get($line['product_id']);
                if (! $product || (string) $product->category_id !== (string) $origin->category_id) {
                    throw new RuntimeException('Todos los productos destino deben pertenecer a la categoría de la materia prima.');
                }
                $lineQuantity = BigDecimal::of((string) $line['quantity']);
                if (! $lineQuantity->isPositive()) {
                    throw new RuntimeException('Las cantidades destino deben ser mayores que cero.');
                }
                $totalOutput = $totalOutput->plus($lineQuantity);
                $weightedValue = $weightedValue->plus($lineQuantity->multipliedBy((string) ($product->latestPrice?->price ?? 1)));
            }
            if ($totalOutput->isGreaterThan($quantity)) {
                throw new RuntimeException('La suma de productos resultantes no puede superar la materia prima procesada.');
            }

            $warehouseId = $data['warehouse_id'] ?? null;
            $inventory = $origin->inventories()->where('warehouse_id', $warehouseId)->lockForUpdate()->first();
            $sourceCost = $inventory?->average_unit_cost ?? $origin->latestCost?->cost ?? '0';
            $sourceTotal = $quantity->multipliedBy((string) $sourceCost);

            $this->inventory->issue($origin, (string) $quantity, $warehouseId, [
                'production_order_id' => $order->id,
                'reference_id' => $order->id,
                'reference_type' => ProductionOrder::class,
                'reason' => 'Procesamiento de materia prima',
            ]);

            foreach ($outputs as $line) {
                $product = $products->get($line['product_id']);
                $lineQuantity = BigDecimal::of((string) $line['quantity']);
                $share = $weightedValue->isZero() ? $lineQuantity->dividedBy($totalOutput, 12, RoundingMode::HalfUp) : $lineQuantity->multipliedBy((string) ($product->latestPrice?->price ?? 1))->dividedBy($weightedValue, 12, RoundingMode::HalfUp);
                $unitCost = $sourceTotal->multipliedBy($share)->dividedBy($lineQuantity, 6, RoundingMode::HalfUp);
                $this->inventory->receive($product, (string) $lineQuantity, $unitCost, $warehouseId, [
                    'production_order_id' => $order->id,
                    'reference_id' => $order->id,
                    'reference_type' => ProductionOrder::class,
                    'reason' => 'Producto resultante de transformación',
                    'cost_source' => 'production_allocation',
                    'batch' => $line['batch_code'] ?? null,
                    'expires_on' => $line['expires_on'] ?? null,
                ]);
            }

            $order->update([
                'produced_quantity' => (string) $totalOutput,
                'status' => 'completed',
                'completed_at' => now(),
                'completed_by' => $userId,
            ]);

            return $order->fresh(['product', 'movements.product']);
        });
    }
}
