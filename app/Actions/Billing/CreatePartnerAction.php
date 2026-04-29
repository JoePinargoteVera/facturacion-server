<?php

namespace App\Actions\Billing;

use App\Models\Partner;
use Illuminate\Support\Str;

class CreatePartnerAction
{
    public function execute(array $data): Partner
    {
        return Partner::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $data['company_id'],
            'type' => $data['type'],
            'name' => $data['name'],
            'identification_type' => $data['identification_type'] ?? null,
            'identification' => $data['identification'] ?? null,
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
        ]);
    }
}
