<?php

namespace App\Actions\Role;

use App\Models\Role;
use Illuminate\Database\Eloquent\Model;

class CreateRoleAction
{
    public function execute(array $data): Model
    {
        return Role::create([
            'name' => $data['name'],
            'active' => $data['active'] ?? true,
        ]);
    }
}
