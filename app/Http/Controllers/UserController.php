<?php

namespace App\Http\Controllers;

use App\Actions\User\CreateUserAction;
use App\Actions\User\SyncUserRolesAction;
use App\Actions\User\UpdateUserAction;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class UserController extends Controller
{
    public function index()
    {
        $users = User::active()->get();

        return ApiResponse::success('Ususarios obtenidos con exito', $users);
    }

    public function create(StoreUserRequest $request, CreateUserAction $action)
    {
        $data = $request->validated();
        $user = $action->execute($data);

        return ApiResponse::success('Usuario creado con exito', $user);
    }

    public function show(mixed $id)
    {
        $user = User::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Usuario obtenido con exito', $user);
    }

    public function edit(mixed $id, UpdateUserRequest $request, UpdateUserAction $action)
    {
        $data = $request->validated();
        $user = User::active()->where('id', $id)->firstOrFail();
        $updatedUser = $action->execute($user, $data);

        return ApiResponse::success('Usuario actualizado con exito', $updatedUser);
    }

    public function softDelete(mixed $id)
    {
        $user = User::active()->where('id', $id)->firstOrFail();
        $user->Update(['active' => false]);

        return ApiResponse::success('Usuario eliminado con exito');
    }

    public function syncRoles(mixed $id, Request $request, SyncUserRolesAction $action)
    {
        $user = User::active()->where('id', $id)->firstOrFail();
        $rolesUpdated = $action->execute($user, $request->input('roles', []));

        return ApiResponse::success('Permisos actualizados con exito', $rolesUpdated);
    }
}
