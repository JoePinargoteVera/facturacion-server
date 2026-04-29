<?php

namespace App\Actions\Billing;

use App\Models\Tax;
use Illuminate\Support\Str;

class CreateTaxAction
{
    public function execute(array $data): Tax
    {
        return Tax::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $data['company_id'],
            'name' => $data['name'],
            'percentage' => $data['percentage'],
            'sri_code' => $data['sri_code'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);
    }
}
