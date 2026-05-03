<?php

namespace App\Http\Controllers;

use App\Http\Requests\Permission\UpdatePermissionRequest;
use App\Actions\Permission\CreatePermissionAction;
use App\Actions\Permission\UpdatePermissionAction;
use App\Models\Permission;
use App\Http\Requests\StorePermissionRequest;
use App\Support\ApiResponse;

class PermissionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $permission = Permission::active()->get();

        return ApiResponse::success('Permisos obtenidos con exito', $permission);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(StorePermissionRequest $request, CreatePermissionAction $action)
    {
        $data = $request->validated();
        $permission = $action->execute($data);

        return ApiResponse::success('Permiso creado con exito', $permission);
    }


    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $permission = Permission::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Permiso obtenido con exito', $permission);
    }


    /**
     * edit the specified resource in storage.
     */
    public function edit(UpdatePermissionRequest $request, UpdatePermissionAction $action, mixed $id)
    {
        $data = $request->validated();
        $permission = Permission::active()->where('id', $id)->firstOrFail();
        $updatedPermission = $action->execute($permission, $data);

        return ApiResponse::success('Permission actualizado con exito', $updatedPermission);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function softDelete(mixed $id)
    {
        $permission = Permission::active()->where('id', $id)->firstOrFail();
        $permission->update(['active'=> false]);

        return ApiResponse::success('Permiso eliminado con exito');
    }
}
