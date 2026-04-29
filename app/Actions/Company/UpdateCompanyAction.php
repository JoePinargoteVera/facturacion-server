<?php

namespace App\Actions\Company;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;

class UpdateCompanyAction
{
    public function execute(Company $company, array $data): Model
    {
        $company->update([
            'name' => $data['name'] ?? $company->name,
            'trade_name' => $data['trade_name'] ?? $company->trade_name,
            'ruc' => $data['ruc'] ?? $company->ruc,
            'email' => $data['email'] ?? $company->email,
            'phone' => $data['phone'] ?? $company->phone,
            'address' => $data['address'] ?? $company->address,
            'active' => $data['active'] ?? $company->active,
            'environment' => $data['environment'] ?? $company->environment,
        ]);

        return $company;
    }
}
