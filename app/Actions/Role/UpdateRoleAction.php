<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;

class UpdateRoleAction
{
    public function execute(Role $role, array $data): Model
    {
        $role->update([
            'name' => $data['name'] ?? $role->name,
            'active' => $data['active'] ?? $role->active,
        ]);

        return $role;
    }
}
