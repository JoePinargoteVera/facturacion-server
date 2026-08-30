<?php

namespace App\Actions\Tax;

use App\Models\Tax;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateTaxAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $tax = Tax::create([
                'name' => $data['name'],
                'percentage' => $data['percentage'],
                'active' => $data['active'] ?? true,
                'sri_code' => $data['sri_code'] ?? null,
            ]);

            return $tax;
        });
    }
}
