<?php

namespace App\Actions\Tax;

use App\Models\Tax;
use Illuminate\Database\Eloquent\Model;

class CreateTaxAction
{
    public function execute(array $data): Model
    {
        return Tax::create([
            'name' => $data['name'],
            'percentage' => $data['percentage'],
            'active' => $data['active'] ?? true,
        ]);
    }
}
