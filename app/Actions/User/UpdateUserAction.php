<?php

namespace App\Actions\User;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class UpdateUserAction
{
    public function execute(User $user, array $data): Model
    {
        return DB::transaction(function () use ($user, $data) {
            $user->update([
                'name' => $data['name'] ?? $user->name,
                'email' => $data['email'] ?? $user->email,
                'active' => $data['active'] ?? $user->active,
            ]);

            if (!empty($data['roles'])) {
                $user->roles()->sync($data['roles']);

                return $user->load('roles');
            }

            return $user;
        });
    }
}
