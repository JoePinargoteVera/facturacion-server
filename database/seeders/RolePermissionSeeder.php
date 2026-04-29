<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $rolePermissions = [
            'Admin' => [
                'create_invoices', 'view_invoices', 'edit_invoices', 'delete_invoices',
                'create_products', 'view_products', 'edit_products', 'delete_products',
                'create_users', 'view_users', 'edit_users', 'delete_users',
                'view_reports', 'export_reports',
                'view_settings', 'edit_settings',
            ],
            'Operator' => [
                'create_invoices', 'view_invoices', 'edit_invoices',
                'view_products', 'edit_products',
                'view_reports',
            ],
            'Accountant' => [
                'view_invoices', 'edit_invoices',
                'view_products',
                'view_reports', 'export_reports',
                'view_settings',
            ],
            'Viewer' => [
                'view_invoices',
                'view_products',
                'view_reports',
            ],
        ];

        foreach ($rolePermissions as $roleName => $permissionNames) {
            $role = Role::where('name', $roleName)->first();

            if ($role) {
                $permissions = Permission::whereIn('name', $permissionNames)->pluck('id');
                $role->permissions()->sync($permissions);
            }
        }
    }
}
