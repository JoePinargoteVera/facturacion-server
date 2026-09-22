<?php

namespace App\Actions\Stock;

use App\Models\Stock;
use Illuminate\Database\Eloquent\Model;

class CreateStockAction
{
    public function execute(array $data)
    {
        // return Stock::create([
        //     'warehouse_id' => $data['warehouse_id'],
        //     'product_id' => $data['product_id'],
        //     'quantity' => $data['quantity'],
        //     'reserved' => $data['reserved'] ?? 0,
        //     'available' => $data['available'] ?? $data['quantity'],
        // ]);
    }
}
