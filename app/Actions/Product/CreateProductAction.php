<?php

namespace App\Actions\Product;

use App\Models\Product;
use Illuminate\Database\Eloquent\Model;

class CreateProductAction
{
    public function execute(array $data): Model
    {
        return Product::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'sku' => $data['sku'] ?? null,
            'category_id' => $data['category_id'] ?? null,
            'price' => $data['price'] ?? 0,
            'cost' => $data['cost'] ?? 0,
            'utility' => $data['utility'],
            'is_service' => $data['is_service'] ?? false,
            'active' => $data['active'] ?? true,
        ]);
    }
}
