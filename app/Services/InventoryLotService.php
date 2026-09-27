<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InventoryMovement;
use App\Models\DocumentItem;
use App\Models\Product;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final class InventoryLotService
{
    /** @param array<string, mixed> $context */
    public function receive(Product $product, string $warehouseId, BigDecimal $quantity, InventoryMovement $movement, array $context): void
    {
        if (! $product->track_batches) {
            return;
        }

        $code = trim((string) ($context['batch'] ?? ''));
        $expiresOn = $context['expires_on'] ?? null;
        if ($code === '') {
            throw new RuntimeException("El producto {$product->name} requiere un lote.");
        }
        if ($product->track_expiration && ! $expiresOn && ! ($context['allow_expired'] ?? false)) {
            throw new RuntimeException("El producto {$product->name} requiere fecha de vencimiento.");
        }
        if ($expiresOn && (string) $expiresOn < now()->toDateString() && ! ($context['allow_expired'] ?? false)) {
            throw new RuntimeException('No se puede ingresar un lote vencido.');
        }

        $lot = DB::table('inventory_lots')->where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)->where('batch_code', $code)->lockForUpdate()->first();
        if ($lot && (string) ($lot->expires_on ?? '') !== (string) ($expiresOn ?? '')) {
            throw new RuntimeException('El lote ya existe con otra fecha de vencimiento.');
        }

        $lotId = $lot?->id ?? (string) Str::uuid();
        if ($lot) {
            DB::table('inventory_lots')->where('id', $lotId)->update([
                'quantity' => (string) BigDecimal::of((string) $lot->quantity)->plus($quantity),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('inventory_lots')->insert([
                'id' => $lotId, 'company_id' => $product->company_id, 'product_id' => $product->id,
                'warehouse_id' => $warehouseId, 'batch_code' => $code, 'expires_on' => $expiresOn,
                'quantity' => (string) $quantity, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->record($movement, $lotId, $quantity, 'in');
    }

    /** @param array<string, mixed> $context
     * @return list<array{batch: string, expires_on: ?string, quantity: string}>
     */
    public function issue(Product $product, string $warehouseId, BigDecimal $quantity, InventoryMovement $movement, array $context): array
    {
        if (! $product->track_batches) {
            return [];
        }

        $lots = DB::table('inventory_lots')->where('product_id', $product->id)
            ->where('warehouse_id', $warehouseId)->where('quantity', '>', 0)
            ->when($context['batch'] ?? null, fn ($query, $code) => $query->where('batch_code', $code))
            ->when($product->track_expiration && ! ($context['allow_expired'] ?? false),
                fn ($query) => $query->whereDate('expires_on', '>=', now()->toDateString()))
            ->orderByRaw('expires_on ASC NULLS LAST')->orderBy('created_at')->lockForUpdate()->get();

        $remaining = $quantity;
        $allocations = [];
        foreach ($lots as $lot) {
            if ($remaining->isZero()) {
                break;
            }
            $available = BigDecimal::of((string) $lot->quantity);
            $take = $available->isLessThan($remaining) ? $available : $remaining;
            DB::table('inventory_lots')->where('id', $lot->id)->update([
                'quantity' => (string) $available->minus($take), 'updated_at' => now(),
            ]);
            $this->record($movement, $lot->id, $take, 'out', $context['document_item_id'] ?? null);
            $allocations[] = ['batch' => $lot->batch_code, 'expires_on' => $lot->expires_on, 'quantity' => (string) $take];
            $remaining = $remaining->minus($take);
        }
        if ($remaining->isPositive()) {
            throw new RuntimeException("No hay lotes vigentes suficientes para {$product->name} en la bodega.");
        }

        return $allocations;
    }

    /** @return list<array{batch: string, expires_on: ?string, quantity: string}> */
    public function saleReturnAllocations(DocumentItem $item, BigDecimal $quantity): array
    {
        $sold = DB::table('inventory_lot_movements as allocations')
            ->join('inventory_movements as movements', 'movements.id', '=', 'allocations.inventory_movement_id')
            ->join('inventory_lots as lots', 'lots.id', '=', 'allocations.inventory_lot_id')
            ->where('allocations.document_item_id', $item->id)
            ->where('allocations.direction', 'out')
            ->selectRaw('lots.id, lots.batch_code, lots.expires_on, SUM(allocations.quantity) AS quantity, MIN(allocations.id) AS first_allocation')
            ->groupBy('lots.id', 'lots.batch_code', 'lots.expires_on')
            ->orderBy('first_allocation')->get();
        $returned = DB::table('inventory_lot_movements as allocations')
            ->join('inventory_movements as movements', 'movements.id', '=', 'allocations.inventory_movement_id')
            ->where('movements.reference_id', $item->id)
            ->where('allocations.direction', 'in')
            ->selectRaw('allocations.inventory_lot_id, SUM(allocations.quantity) AS quantity')
            ->groupBy('allocations.inventory_lot_id')->pluck('quantity', 'inventory_lot_id');

        $remaining = $quantity;
        $rows = [];
        foreach ($sold as $lot) {
            $available = BigDecimal::of((string) $lot->quantity)->minus((string) ($returned[$lot->id] ?? '0'));
            if (! $available->isPositive()) {
                continue;
            }
            $take = $available->isLessThan($remaining) ? $available : $remaining;
            $rows[] = ['batch' => $lot->batch_code, 'expires_on' => $lot->expires_on, 'quantity' => (string) $take];
            $remaining = $remaining->minus($take);
            if ($remaining->isZero()) {
                break;
            }
        }
        if ($remaining->isPositive()) {
            throw new RuntimeException('No se encontraron los lotes originales de la venta para devolver.');
        }

        return $rows;
    }

    private function record(InventoryMovement $movement, string $lotId, BigDecimal $quantity, string $direction, ?string $documentItemId = null): void
    {
        DB::table('inventory_lot_movements')->insert([
            'inventory_movement_id' => $movement->id,
            'inventory_lot_id' => $lotId,
            'document_item_id' => $documentItemId,
            'quantity' => (string) $quantity,
            'direction' => $direction,
        ]);
    }
}
