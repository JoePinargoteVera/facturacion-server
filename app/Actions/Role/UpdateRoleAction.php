<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdateRoleAction
{
    public function execute(Role $role, array $data): Model
    {
        return DB::transaction(function () use ($role, $data) {
            $role->update([
                'name' => $data['name'] ?? $role->name,
                'description' => $data['description'] ?? $role->description,
                'active' => $data['active'] ?? $role->active,
            ]);

            if (array_key_exists('permissions', $data) && is_array($data['permissions'])) {
                $role->permissions()->sync($data['permissions']);

                return $role->load('permissions');
            }

            return $role->load('permissions');
        });
    }
}
