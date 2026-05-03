<?php

namespace App\Actions\User;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class SyncUserRolesAction
{
    public function execute(User $user, array $roles)
    {
        return DB::transaction(function () use ($user, $roles) {
            $user->roles()->sync($roles);

            return $user->load('roles');
        });
    }
}
