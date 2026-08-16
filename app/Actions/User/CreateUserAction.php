<?php

namespace App\Actions\User;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CreateUserAction
{
    public function execute(array $data): Model
    {
        return DB::transaction(function () use ($data) {
            $user = User::query()->create([
                'id' => (string) Str::uuid(),
                'company_id' => $data['company_id'],
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'active' => $data['active'] ?? true,
            ]);

            if (!empty($data['roles']) && is_array($data['roles'])) {
                $user->roles()->sync($data['roles']);
            }

            return $user->fresh(['company:id,name', 'roles:id,name']);
        });
    }
}
