<?php

namespace App\Actions\Partner;

use App\Models\Partner;
use Illuminate\Support\Facades\DB;

class UpdatePartnerAction
{
    public function execute(Partner $partner, array $data): Partner
    {
        return DB::transaction(function () use ($partner, $data) {
            $roles = $data['roles'] ?? (isset($data['type']) ? [$data['type']] : null);
            $partner->update([
                'company_id' => $data['company_id'] ?? $partner->company_id,
                'type' => $roles ? (in_array('customer', $roles, true) ? 'customer' : 'supplier') : $partner->type,
                'name' => $data['name'] ?? $partner->name,
                'identification_type' => $data['identification_type'] ?? $partner->identification_type,
                'identification' => $data['identification'] ?? $partner->identification,
                'email' => $data['email'] ?? $partner->email,
                'phone' => $data['phone'] ?? $partner->phone,
                'address' => $data['address'] ?? $partner->address,
                'active' => $data['active'] ?? $partner->active,
            ]);

            if ($roles !== null) {
                $roles = array_values(array_unique($roles));
                $partner->roles()->delete();
                $partner->roles()->createMany(array_map(
                    fn (string $role): array => [
                        'company_id' => $partner->company_id,
                        'role' => $role,
                        'active' => (bool) $partner->active,
                    ],
                    $roles,
                ));
            } elseif (array_key_exists('active', $data)) {
                $partner->roles()->update(['active' => (bool) $partner->active]);
            }

            return $partner->load('roles');
        });
    }
}
