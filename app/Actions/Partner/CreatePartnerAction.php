<?php

namespace App\Actions\Partner;

use App\Models\Partner;
use Illuminate\Database\Eloquent\Model;

class CreatePartnerAction
{
    public function execute(array $data): Model
    {
        return Partner::create([
            'type' => $data['type'],
            'name' => $data['name'],
            'identification_type' => $data['identification_type'] ?? null,
            'identification' => $data['identification'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'active' => $data['active'] ?? true,
        ]);
    }
}
