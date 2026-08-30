<?php

namespace App\Actions\Company;

use App\Models\Company;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateCompanyAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $company = Company::create([
                'name' => $data['name'],
                'trade_name' => $data['trade_name'] ?? null,
                'ruc' => $data['ruc'],
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'active' => $data['active'] ?? true,
                'environment' => $data['environment'] ?? 'test',
            ]);

            // Aquí puedes agregar lógica adicional, como crear registros relacionados, enviar notificaciones, etc.

            return $company;
        });
    }
}
