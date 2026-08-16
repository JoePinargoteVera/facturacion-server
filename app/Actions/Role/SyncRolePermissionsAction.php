<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SyncRolePermissionsAction
{

    public function execute(Role $role, array $permissions): Model
    {
        return DB::transaction(function () use ($role, $permissions) {
            $role->permissions()->sync($permissions);
            $role->users()->pluck('users.id')->each(
                fn (string $userId) => Cache::forget("user_permissions_{$userId}")
            );

            return $role->load('permissions');
        });
    }
}
