<?php

namespace App\Actions\Company;

use App\Actions\BaseAction;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

class UpdateCompanyAction
{
    public function execute(Company $company, array $data): Company
    {
        return DB::transaction(function () use ($company, $data) {
            $company->fill($data);

            $company->save();

            // dd($company);

            return $company;
        });
    }
}
