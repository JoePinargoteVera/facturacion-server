<?php

namespace App\Actions\Permission;

use App\Models\Permission;
use Illuminate\Database\Eloquent\Model;

class UpdatePermissionAction
{
    public function execute(Permission $permission, array $data): Model
    {
        $permission->update([
            'name' => $data['name'] ?? $permission->name,
            'description' => $data['description'] ?? $permission->description,
            'active' => $data['active'] ?? $permission->active,
        ]);

        return $permission;
    }
}
