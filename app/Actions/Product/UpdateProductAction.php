<?php

namespace App\Actions\Product;

use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdateProductAction
{
    public function execute(Product $product, array $data): Model
    {
        return DB::transaction(function () use ($product, $data) {
            $product->fill($data);
            $product->save();

            if (isset($data['price'])) {
                ProductPrice::create([
                    'product_id' => $product->id,
                    'price' => $data['price'],
                    'type' => $data['price_type'],
                    'starts_at' => $data['price_starts_at'],
                    'ends_at' => $data['ends_at'],
                    'currency' => $data['currency']
                ]);
            }

            if (isset($data['cost'])) {
                ProductCost::create([
                    'product_id' => $product->id,
                    'cost' => $data['cost'],
                    'effective_from' => $data['effective_from']
                ]);
            }

            return $product;
        });
    }
}
