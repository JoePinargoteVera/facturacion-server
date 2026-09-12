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
        $users = User::active()
            ->with(['roles:id,name'])
            ->where('active', true)
            ->get();

        return ApiResponse::success('Usuarios obtenidos con exito', $users);
    }

    public function create(StoreUserRequest $request, CreateUserAction $action)
    {
        $user = $action->execute($request->validated());

        return ApiResponse::success('Usuario creado con exito', $user);
    }

    public function show(mixed $id)
    {
        $user = User::active()->where('id', $id)->with(['roles:id,name'])->firstOrFail();

        return ApiResponse::success('Usuario obtenido con exito', $user);
    }

    public function edit(mixed $id, UpdateUserRequest $request, UpdateUserAction $action)
    {
        $user = User::active()->where('id', $id)->firstOrFail();
        $data = $request->validated();
        $updatedUser = $action->execute($user, $data);

        return ApiResponse::success('Usuario actualizado con exito', $updatedUser);
    }

    public function softDelete(mixed $id)
    {
        if ((string) request()->user()?->id === (string) $id) {
            return ApiResponse::error('No puedes eliminar tu propio usuario.', null, 422);
        }

        $user = User::active()
            ->where('id', $id)
            ->firstOrFail();

        $user->updateOrFail(['active' => false]);

        return ApiResponse::success('Usuario eliminado con exito');
    }

    public function syncRoles(mixed $id, Request $request, SyncUserRolesAction $action)
    {
        $payload = $request->validate([
            'roles' => ['array'],
            'roles.*' => ['uuid', 'exists:roles,id'],
        ]);

        $user = User::query()
            ->where('active', true)
            ->whereKey($id)
            ->firstOrFail();

        $rolesUpdated = $action->execute($user, $payload['roles'] ?? []);

        return ApiResponse::success('Roles actualizados con exito', $rolesUpdated);
    }
}
