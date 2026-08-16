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
            $updatePayload =  [
                'company_id' => $data['company_id'] ?? $user->company_id,
                'name' => $data['name'] ?? $user->name,
                'email' => $data['email'] ?? $user->email,
                'active' => $data['active'] ?? $user->active,
            ];

            if (array_key_exists('password', $data) && filled($data['password'])) {
                $updatePayload['password'] = $data['password'];
            }

            $user->update($updatePayload);

            if (array_key_exists('roles', $data) && is_array($data['roles'])) {
                $user->roles()->sync($data['roles']);
            }

            return $user->fresh(['company:id,name', 'roles:id,name']);
        });
    }
}
