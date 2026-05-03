<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class SyncRolePermissionsAction
{

    public function execute(Role $role, array $permissions): Model
    {
        return DB::transaction(function () use ($role, $permissions) {
            $role->permissions()->sync($permissions);

            return $role->load('permissions');
        });
    }
}
