<?php

namespace App\Actions\Stock;

use App\Models\Stock;
use Illuminate\Database\Eloquent\Model;

class UpdateStockAction
{
    public function execute(Stock $stock, array $data): Model
    {
        $stock->update([
            'quantity' => $data['quantity'] ?? $stock->quantity,
            'reserved' => $data['reserved'] ?? $stock->reserved,
            'available' => $data['available'] ?? $stock->available,
        ]);

        return $stock;
    }
}
