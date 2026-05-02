<?php

namespace App\Actions\Product;

use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\ProductPrice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateProductAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $product = Product::create([
                'name' => $data['name'],
                'barcode' => $data['barcode'],
                'description' => $data['description'] ?? null,
                'sku' => $data['sku'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'company_id' => $data['company_id'],
                'is_service' => $data['is_service'] ?? false,
                'active' => $data['active'] ?? true,
                'default_dicount_percent' => $data['default_discount_percent'],
                'tax_id' => $data['tax_id'],
                'tax_included' => $data['tax_included'],
                'metadata' => $data['metadata']
            ]);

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

            if ($data['type'] === 'product') {
                Inventory::create([
                    'product_id' => $product->id,
                    'stock' => $data['quantity'] ?? 0,
                    'reserved_stock' => $data['reserved_stock'],
                    'min_stock' => $data['min_stock'],
                    'warehouse_id' => $data['warehouse_id']
                ]);
            }

            InventoryMovement::create([
                'product_id' => $product->id,
                'warehouse_id' => $data['warehouse_id'],
                'type' => 'in',
                'quantity' => $data['quantity'],
                'reason' => 'stock inicial',
                'movement_date' => $data['movement_date']
            ]);

            return $product;
        });
    }
}
