<?php

namespace App\Actions\Billing;

use App\Models\Company;
use Illuminate\Support\Str;

class CreateCompanyAction
{
    public function execute(array $data): Company
    {
        return Company::query()->create([
            'id' => (string) Str::uuid(),
            'name' => $data['name'],
            'trade_name' => $data['trade_name'] ?? null,
            'ruc' => $data['ruc'],
            'email' => $data['email'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'environment' => $data['environment'],
        ]);
    }
}
