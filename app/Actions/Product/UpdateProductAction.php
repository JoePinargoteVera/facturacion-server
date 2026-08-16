<?php

namespace App\Actions\Product;

use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UpdateProductAction
{
    public function execute(Product $product, array $data): Model
    {
        return DB::transaction(function () use ($product, $data) {
            $product->fill([
                'name' => $this->value($data, 'name', $product->name),
                'description' => $this->value($data, 'description', $product->description),
                'sku' => $this->value($data, 'sku', $product->sku),
                'barcode' => $this->value($data, 'barcode', $product->barcode),
                'category_id' => $this->value($data, 'category_id', $product->category_id),
                'type' => $this->value($data, 'type', $product->type),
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

            return $product->fresh(['category:id,name', 'tax:id,name,percentage,sri_code', 'latestPrice', 'latestCost']);
        });
    }

    private function value(array $data, string $key, mixed $fallback): mixed
    {
        return array_key_exists($key, $data) ? $data[$key] : $fallback;
    }
}
