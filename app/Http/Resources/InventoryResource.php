<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class InventoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $available = max(0, (int) $this->stock - (int) $this->reserved_stock);

        return [
            'id' => $this->id,
            'product_id' => $this->product_id,
            'product_name' => $this->product?->name,
            'sku' => $this->product?->sku,
            'barcode' => $this->product?->barcode,
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse?->name,
            'stock' => (int) $this->stock,
            'reserved_stock' => (int) $this->reserved_stock,
            'available_stock' => $available,
            'min_stock' => $this->min_stock !== null ? (int) $this->min_stock : null,
            'average_unit_cost' => (float) $this->average_unit_cost,
            'inventory_value' => (float) $this->inventory_value,
            'cost_is_estimated' => (bool) $this->cost_is_estimated,
            'cost_calculated_at' => $this->cost_calculated_at?->toIso8601String(),
            'status' => $available <= 0
                ? 'out'
                : (((int) $this->min_stock > 0 && $available <= (int) $this->min_stock) ? 'low' : 'available'),
        ];
    }
}
