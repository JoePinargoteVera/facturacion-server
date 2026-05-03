<?php

namespace App\Actions\Permission;

use App\Models\Permission;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdatePermissionAction
{
    public function execute(Permission $permission, array $data): Model
    {
        return DB::transaction(function () use ($permission, $data) {
            $permission->update([
                'name' => $data['name'] ?? $permission->name,
                'description' => $data['description'] ?? $permission->description,
                'active' => $data['active'] ?? $permission->active,
            ]);

            return $permission;
        });
    }
}
