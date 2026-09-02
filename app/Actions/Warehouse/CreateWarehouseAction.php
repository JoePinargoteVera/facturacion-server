<?php

namespace App\Actions\Warehouse;

use App\Models\Warehouse;

final class CreateWarehouseAction
{
    public function execute(array $data): Warehouse
    {
        return Warehouse::query()->create([
            'name' => $data['name'],
            'location' => $data['location'] ?? null,
            'active' => $data['active'] ?? true,
        ]);
    }
}
