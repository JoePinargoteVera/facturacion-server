<?php

namespace App\Actions\Product;

use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class UpdateProductAction
{
    public function execute(Product $product, array $data): Model
    {
        return DB::transaction(function () use ($product, $data) {
            $nextType = (string) $this->value($data, 'type', $product->type);
            $nextTracksInventory = $nextType !== 'service'
                && (bool) $this->value($data, 'track_inventory', $product->track_inventory ?? true);
            if (! $nextTracksInventory && $product->inventories()
                ->where(fn ($query) => $query->where('stock', '<>', 0)->orWhere('reserved_stock', '<>', 0))
                ->exists()) {
                throw new RuntimeException('No se puede desactivar el inventario mientras existan cantidades registradas.');
            }

            $nextUnitId = (string) $this->value($data, 'base_unit_id', $product->base_unit_id);
            if ($nextUnitId !== (string) $product->base_unit_id && $product->inventories()->where('stock', '<>', 0)->exists()) {
                throw new RuntimeException('No se puede cambiar la unidad base mientras exista stock.');
            }

            $product->fill([
                'name' => $this->value($data, 'name', $product->name),
                'description' => $this->value($data, 'description', $product->description),
                'sku' => $this->value($data, 'sku', $product->sku),
                'barcode' => $this->value($data, 'barcode', $product->barcode),
                'category_id' => $this->value($data, 'category_id', $product->category_id),
                'type' => $nextType,
                'base_unit_id' => $this->value($data, 'base_unit_id', $product->base_unit_id),
                'track_inventory' => $nextTracksInventory,
                'allow_fractional_quantity' => $this->value($data, 'allow_fractional_quantity', $product->allow_fractional_quantity),
                'track_batches' => $this->value($data, 'track_batches', $product->track_batches),
                'track_expiration' => $this->value($data, 'track_expiration', $product->track_expiration),
                'track_serial_numbers' => $this->value($data, 'track_serial_numbers', $product->track_serial_numbers),
                'active' => $this->value($data, 'active', $product->active),
                'default_discount_percent' => $this->value($data, 'default_discount_percent', $product->default_discount_percent),
                'tax_id' => $this->value($data, 'tax_id', $product->tax_id),
                'tax_included' => $this->value($data, 'tax_included', $product->tax_included),
                'metadata' => $this->value($data, 'metadata', $product->metadata),
            ]);
            $product->save();

            if (array_key_exists('price', $data) && $data['price'] !== null) {
                ProductPrice::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'type' => $data['price_type'] ?? 'sale',
                    'price' => $data['price'],
                    'currency' => $data['currency'] ?? 'USD',
                    'starts_at' => $data['price_starts_at'] ?? null,
                    'ends_at' => $data['price_ends_at'] ?? null,
                    'active' => true,
                ]);
            }

            if (array_key_exists('cost', $data) && $data['cost'] !== null) {
                ProductCost::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'cost' => $data['cost'],
                    'effective_from' => $data['effective_from'] ?? now(),
                ]);
            }

            return $product->fresh(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost']);
        });
    }

    private function value(array $data, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $data) ? $data[$key] : $fallback;
    }
}
