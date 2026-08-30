<?php

namespace App\Actions\User;

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SyncUserRolesAction
{
    public function execute(User $user, array $roles)
    {
        $allowed = Role::query()->whereIn('id', $roles)->where('active', true)->count();
        if ($allowed !== count(array_unique($roles))) {
            throw ValidationException::withMessages(['roles' => ['Uno o mas roles no pertenecen a esta empresa.']]);
        }

        return DB::transaction(function () use ($user, $roles) {
            $user->roles()->sync($roles);
            Cache::forget("user_permissions_{$user->id}");

            return $user->load('roles');
        });
    }
}
