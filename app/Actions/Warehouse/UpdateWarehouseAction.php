<?php

namespace App\Actions\Warehouse;

use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;

class UpdateWarehouseAction
{
    public function execute(Warehouse $warehouse, array $data): Model
    {
        $warehouse->update([
            'name' => $data['name'] ?? $warehouse->name,
            'location' => $data['location'] ?? $warehouse->location,
            'active' => $data['active'] ?? $warehouse->active,
        ]);

        return $warehouse;
    }
}
