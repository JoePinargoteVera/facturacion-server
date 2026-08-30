<?php

namespace App\Http\Controllers;

use App\Actions\Permission\CreatePermissionAction;
use App\Actions\Permission\UpdatePermissionAction;
use App\Http\Requests\Permission\StorePermissionRequest;
use App\Http\Requests\Permission\UpdatePermissionRequest;
use App\Models\Permission;
use App\Support\ApiResponse;

class PermissionController extends Controller
{
    public function index()
    {
        $permissions = Permission::active()->orderBy('name')->get();

        return ApiResponse::success('Permisos obtenidos con exito', $permissions);
    }

    public function create(StorePermissionRequest $request, CreatePermissionAction $action)
    {
        $permission = $action->execute($request->validated());

        return ApiResponse::success('Permiso creado con exito', $permission);
    }

    public function show(mixed $id)
    {
        $permission = Permission::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Permiso obtenido con exito', $permission);
    }

    public function edit(mixed $id, UpdatePermissionRequest $request, UpdatePermissionAction $action)
    {
        $permission = Permission::active()->where('id', $id)->firstOrFail();
        $updatedPermission = $action->execute($permission, $request->validated());

        return ApiResponse::success('Permiso actualizado con exito', $updatedPermission);
    }

    public function softDelete(mixed $id)
    {
        $permission = Permission::active()->where('id', $id)->firstOrFail();
        $permission->updateOrFail(['active' => false]);

        return ApiResponse::success('Permiso eliminado con exito');
    }
}
