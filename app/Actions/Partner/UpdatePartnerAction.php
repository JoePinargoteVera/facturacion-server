<?php

namespace App\Actions\Partner;

use App\Models\Partner;
use Illuminate\Database\Eloquent\Model;

class UpdatePartnerAction
{
    public function execute(Partner $partner, array $data): Model
    {
        $partner->update([
            'type' => $data['type'] ?? $partner->type,
            'name' => $data['name'] ?? $partner->name,
            'identification_type' => $data['identification_type'] ?? $partner->identification_type,
            'identification' => $data['identification'] ?? $partner->identification,
            'email' => $data['email'] ?? $partner->email,
            'phone' => $data['phone'] ?? $partner->phone,
            'address' => $data['address'] ?? $partner->address,
            'active' => $data['active'] ?? $partner->active,
        ]);

        return $partner;
    }
}
