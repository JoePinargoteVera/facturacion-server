<?php

namespace App\Actions\Product;

use App\Models\Product;
use Illuminate\Database\Eloquent\Model;

class UpdateProductAction
{
    public function execute(Product $product, array $data): Model
    {
        $product->update([
            'name' => $data['name'] ?? $product->name,
            'description' => $data['description'] ?? $product->description,
            'sku' => $data['sku'] ?? $product->sku,
            'category_id' => $data['category_id'] ?? $product->category_id,
            'price' => $data['price'] ?? $product->price,
            'cost' => $data['cost'] ?? $product->cost,
            'is_service' => $data['is_service'] ?? $product->is_service,
            'active' => $data['active'] ?? $product->active,
        ]);

        return $product;
    }
}
