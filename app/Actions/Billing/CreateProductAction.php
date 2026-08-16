<?php

namespace App\Actions\Billing;

use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateProductAction
{
    public function execute(array $data): Product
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
                'type' => ($data['is_service'] ?? false) ? 'service' : 'product',
                'active' => true,
                'tax_id' => $data['tax_id'] ?? null,
                'tax_included' => $data['tax_included'] ?? false,
            ]);

            if (array_key_exists('price', $data) && $data['price'] !== null) {
                ProductPrice::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'type' => 'sale',
                    'price' => $data['price'],
                    'currency' => $data['currency'] ?? 'USD',
                    'active' => true,
                ]);
            }

            if (array_key_exists('cost', $data) && $data['cost'] !== null) {
                ProductCost::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'cost' => $data['cost'],
                    'effective_from' => now(),
                ]);
            }

            return $product->fresh(['latestPrice', 'latestCost']);
        });
    }
}
