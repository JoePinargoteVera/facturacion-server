<?php

namespace App\Actions\Billing;

use App\Models\Product;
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
                'category_id' => $data['category_id'] ?? null,
                'price' => $data['price'] ?? null,
                'cost' => $data['cost'] ?? null,
                'is_service' => $data['is_service'] ?? false,
            ]);

            return $product;
        });
    }
}
