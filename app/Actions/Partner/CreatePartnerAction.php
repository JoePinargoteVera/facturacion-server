<?php

namespace App\Actions\Partner;

use App\Models\Partner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreatePartnerAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $partner = Partner::create([
                'type' => $data['type'],
                'name' => $data['name'],
                'identification_type' => $data['identification_type'] ?? null,
                'identification' => $data['identification'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'active' => $data['active'] ?? true,
                'company_id' => $data['company_id']
            ]);

            return $partner;
        });
    }
}
