<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class InventoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $stock = BigDecimal::of((string) $this->stock)->toScale(6);
        $reserved = BigDecimal::of((string) $this->reserved_stock)->toScale(6);
        $available = $stock->minus($reserved);
        if ($available->isNegative()) {
            $available = BigDecimal::zero()->toScale(6);
        }
        $minimum = $this->min_stock !== null ? BigDecimal::of((string) $this->min_stock)->toScale(6) : null;

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->product?->name,
            'product_type' => $this->product?->type,
            'track_batches' => (bool) $this->product?->track_batches,
            'track_expiration' => (bool) $this->product?->track_expiration,
            'category_id' => $this->product?->category_id,
            'category_name' => $this->product?->category?->name,
            'sku' => $this->product?->sku,
            'barcode' => $this->product?->barcode,
            'base_unit' => $this->product?->baseUnit ? [
                'id' => $this->product->baseUnit->id,
                'code' => $this->product->baseUnit->code,
                'name' => $this->product->baseUnit->name,
                'symbol' => $this->product->baseUnit->symbol,
                'dimension' => $this->product->baseUnit->dimension,
                'decimal_precision' => (int) $this->product->baseUnit->decimal_precision,
            ] : null,
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'stock' => (string) $stock,
            'reserved_stock' => (string) $reserved,
            'available_stock' => (string) $available,
            'min_stock' => $minimum !== null ? (string) $minimum : null,
            'average_unit_cost' => (string) $this->average_unit_cost,
            'inventory_value' => (string) $this->inventory_value,
            'cost_is_estimated' => (bool) $this->cost_is_estimated,
            'cost_calculated_at' => $this->cost_calculated_at?->toIso8601String(),
            'status' => ! $available->isPositive()
                ? 'out'
                : ($minimum?->isPositive() && $available->isLessThanOrEqualTo($minimum) ? 'low' : 'available'),
        ];
    }
}
