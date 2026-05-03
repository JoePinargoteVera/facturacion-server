<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CreateRoleAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $role = Role::create([
                'name' => $data['name'],
                'active' => $data['active'] ?? true,
            ]);

            return $role;
        });
    }
}
