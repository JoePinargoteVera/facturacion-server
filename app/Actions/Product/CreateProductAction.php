<?php

namespace App\Actions\Product;

use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateProductAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $product = Product::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $data['company_id'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'sku' => $data['sku'] ?? null,
                'barcode' => $data['barcode'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'type' => $data['type'] ?? 'product',
                'base_unit_id' => $data['base_unit_id'],
                'track_inventory' => $data['track_inventory'],
                'allow_fractional_quantity' => $data['allow_fractional_quantity'] ?? false,
                'track_batches' => $data['track_batches'] ?? false,
                'track_expiration' => $data['track_expiration'] ?? false,
                'track_serial_numbers' => $data['track_serial_numbers'] ?? false,
                'active' => $data['active'] ?? true,
                'default_discount_percent' => $data['default_discount_percent'] ?? null,
                'tax_id' => $data['tax_id'] ?? null,
                'tax_included' => $data['tax_included'] ?? false,
                'metadata' => $data['metadata'] ?? null,
            ]);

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
}
