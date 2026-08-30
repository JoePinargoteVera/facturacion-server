<?php

namespace App\Actions\Billing;

use App\Models\Partner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreatePartnerAction
{
    public function execute(array $data): Partner
    {
        return DB::transaction(function () use ($data): Partner {
            $roles = array_values(array_unique($data['roles'] ?? [$data['type']]));
            $partner = Partner::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $data['company_id'],
                'type' => in_array('customer', $roles, true) ? 'customer' : 'supplier',
                'name' => $data['name'],
                'identification_type' => $data['identification_type'] ?? null,
                'identification' => $data['identification'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
            ]);
            $partner->roles()->createMany(array_map(
                fn (string $role): array => ['company_id' => $partner->company_id, 'role' => $role, 'active' => true],
                $roles,
            ));

            return $partner->load('roles');
        });
    }
}
