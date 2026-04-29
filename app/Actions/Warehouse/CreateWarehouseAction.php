<?php

namespace App\Actions\Warehouse;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;

class CreateWarehouseAction
{
    public function execute(array $data): Model
    {
        return Warehouse::create([
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'active' => $data['active'] ?? true,
        ]);
    }
}
