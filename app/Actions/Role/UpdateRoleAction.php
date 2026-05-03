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
                'active' => $data['active'] ?? $role->active,
            ]);

            return $role;
        });
    }
}
