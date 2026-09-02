<?php

namespace App\Actions\Warehouse;

use App\Models\Warehouse;

final class UpdateWarehouseAction
{
    public function execute(Warehouse $warehouse, array $data): Warehouse
    {
        $warehouse->fill($data)->save();

        return $warehouse->refresh();
    }
}
