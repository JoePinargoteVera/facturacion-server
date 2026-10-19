<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Services\CompanyDefaultsProvisioner;
use Illuminate\Database\Seeder;

final class CompanyDefaultsSeeder extends Seeder
{
    public function run(CompanyDefaultsProvisioner $defaults): void
    {
        Company::query()->where('active', true)->each($defaults->ensureFor(...));
    }
}
