<?php

namespace App\Actions\Tax;

use App\Models\Tax;
use Illuminate\Database\Eloquent\Model;

class UpdateTaxAction
{
    public function execute(Tax $tax, array $data): Model
    {
        $tax->update([
            'name' => $data['name'] ?? $tax->name,
            'percentage' => $data['percentage'] ?? $tax->percentage,
            'active' => $data['active'] ?? $tax->active,
        ]);

        return $tax;
    }
}
