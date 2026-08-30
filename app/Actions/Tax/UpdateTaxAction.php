<?php

namespace App\Actions\Tax;

use App\Models\Tax;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdateTaxAction
{
    public function execute(Tax $tax, array $data): Model
    {
        return DB::transaction(function () use ($tax, $data) {
            $tax->update([
                'name' => $data['name'] ?? $tax->name,
                'percentage' => $data['percentage'] ?? $tax->percentage,
                'active' => $data['active'] ?? $tax->active,
                'company_id' => $data['company_id'] ?? $tax->company_id,
                'sri_code' => $data['sri_code'] ?? $tax->sri_code,
            ]);

            return $tax;
        });
    }
}
