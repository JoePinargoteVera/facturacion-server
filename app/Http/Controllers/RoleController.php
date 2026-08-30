<?php

namespace App\Http\Controllers;

use App\Actions\Role\CreateRoleAction;
use App\Actions\Role\SyncRolePermissionsAction;
use App\Actions\Role\UpdateRoleAction;
use App\Http\Requests\Role\StoreRoleRequest;
use App\Http\Requests\Role\UpdateRoleRequest;
use App\Models\Role;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function index()
    {
        $roles = Role::active()
            ->with('permissions')
            ->orderBy('name')
            ->get();

        return ApiResponse::success('Roles obtenidos con exito', $roles);
    }

    public function create(StoreRoleRequest $request, CreateRoleAction $action)
    {
        $role = $action->execute($request->validated());

        return ApiResponse::success('Rol creado con exito', $role);
    }

    public function show(mixed $id)
    {
        $role = Role::active()->where('id', $id)->with('permissions')->firstOrFail();

        return ApiResponse::success('Rol obtenido con exito', $role);
    }

    public function showRolePermissions(mixed $id)
    {
        $role = Role::query()
            ->where('active', true)
            ->whereKey($id)
            ->with('permissions')
            ->firstOrFail();

        return ApiResponse::success('Permisos del rol obtenidos con exito', $role->permissions);
    }

    public function edit(mixed $id, UpdateRoleRequest $request, UpdateRoleAction $action)
    {
        $role = Role::active()->where('is_system', false)->whereKey($id)->firstOrFail();
        $updatedRole = $action->execute($role, $request->validated());

        return ApiResponse::success('Rol actualizado con exito', $updatedRole);
    }

    public function softDelete(mixed $id)
    {
        $role = Role::active()->where('is_system', false)->whereKey($id)->firstOrFail();

        $role->updateOrFail(['active' => false]);

        return ApiResponse::success('Rol eliminado con exito');
    }

    public function syncPermissions(mixed $id, Request $request, SyncRolePermissionsAction $action)
    {
        $payload = $request->validate([
            'permissions' => ['array'],
            'permissions.*' => ['uuid', 'exists:permissions,id'],
        ]);

        $role = Role::active()->where('is_system', false)->whereKey($id)->firstOrFail();

        $updatedRole = $action->execute($role, $payload['permissions'] ?? []);

        return ApiResponse::success('Permisos actualizados con exito', $updatedRole);
    }
}
