<?php

namespace App\Actions\Partner;

use App\Models\Partner;
use Illuminate\Support\Facades\DB;

class CreatePartnerAction
{
    public function execute(array $data): Partner
    {
        return DB::transaction(function () use ($data) {
            $roles = array_values(array_unique($data['roles'] ?? [$data['type']]));
            $partner = Partner::create([
                'type' => in_array('customer', $roles, true) ? 'customer' : 'supplier',
                'name' => $data['name'],
                'identification_type' => $data['identification_type'] ?? null,
                'identification' => $data['identification'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'active' => $data['active'] ?? true,
                'company_id' => $data['company_id'],
            ]);

            $partner->roles()->createMany(array_map(
                fn (string $role): array => [
                    'company_id' => $partner->company_id,
                    'role' => $role,
                    'active' => (bool) $partner->active,
                ],
                $roles,
            ));

            return $partner->load('roles');
        });
    }
}
