<?php

namespace App\Http\Controllers;

use App\Actions\Role\CreateRoleAction;
use App\Actions\Role\UpdateRoleAction;
use App\Actions\Role\SyncRolePermissionsAction;
use App\Http\Requests\Role\StoreRoleRequest;
use App\Http\Requests\Role\UpdateRoleRequest;
use App\Models\Role;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $roles = Role::active()->get();
        return ApiResponse::success('Roles obtenidos con exito', $roles);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(StoreRoleRequest $request, CreateRoleAction $action)
    {
        $data = $request->validated();
        $role = $action->execute($data);

        return ApiResponse::success('Rol creado con exito', $role);
    }

    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $role = Role::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Role obtenido con exito', $role);
    }
    
    public function showRolePermissions(mixed $id)
    {
        $role = Role::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Role obtenido con exito', $role->load('permissions'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UpdateRoleRequest $request, UpdateRoleAction $action, mixed $id)
    {
        $data = $request->validated();
        $role = Role::active()->where('id', $id)->firstOrFail();
        // $role = Role::where( 'id', $id)->firstOrFail();

        $updatedRole = $action->execute($role, $data);

        return ApiResponse::success('Role Actualizado con exito', $updatedRole);
    }

    /**
     * change status of the especified resource
     */

    public function softDelete(mixed $id)
    {
        $role = Role::active()->where('id', $id)->firstOrFail();

        $role->Update([
            'active' => false
        ]);

        return ApiResponse::success('Producto eliminado con exito');
    }

    public function syncPermissions(mixed $id, Request $request, SyncRolePermissionsAction $action)
    {
        $role = Role::active()->where('id', $id)->firstOrFail();
        $permissionsUpdated = $action->execute($role, $request->input('permissions', []));

        return ApiResponse::success('Permisos actualizados con exito', $permissionsUpdated);
    }
}
