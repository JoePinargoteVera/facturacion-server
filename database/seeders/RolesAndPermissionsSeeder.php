<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Role;
use App\Models\Permission;
use Illuminate\Support\Str;

class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Definir permisos
        $permissions = [

            // Users
            'users.create',
            'users.read',
            'users.update',
            'users.delete',
            'users.assign_roles',

            // Roles
            'roles.create',
            'roles.read',
            'roles.update',
            'roles.delete',

            // Permissions
            'permissions.read',

            // Partners
            'partners.create',
            'partners.read',
            'partners.update',
            'partners.delete',

            // Categories
            'categories.create',
            'categories.read',
            'categories.update',
            'categories.delete',

            // Products
            'products.create',
            'products.read',
            'products.update',
            'products.delete',
            'products.update_price',
            'products.update_cost',

            // Inventory
            'inventory.read',
            'inventory.adjust',
            'inventory.move',

            // Documents (facturación)
            'documents.create',
            'documents.read',
            'documents.update',
            'documents.delete',
            'documents.issue',
            'documents.cancel',
            'documents.send',

            // Payments
            'payments.create',
            'payments.read',
            'payments.delete',

            // Reports
            'reports.view',
            'reports.export',

            // Settings
            'settings.read',
            'settings.update',

            // SRI
            'sri.send',
            'sri.resend',
            'sri.check_status',

            // Otros
            'dashboard.view',
            'audit_logs.read',
        ];

        // 2. Crear permisos (idempotente)
        foreach ($permissions as $perm) {
            Permission::firstOrCreate(
                ['name' => $perm],
                [
                    'id' => (string) Str::uuid(),
                    'description' => $perm,
                    'active' => true,
                ]
            );
        }

        // 3. Crear roles
        $roles = [
            'Admin',
            'Facturador',
            'Gestor de Inventario',
            'Contador',
        ];

        $roleModels = [];

        foreach ($roles as $roleName) {
            $roleModels[$roleName] = Role::firstOrCreate(
                ['name' => $roleName],
                [
                    'id' => (string) Str::uuid(),
                    'active' => true,
                ]
            );
        }

        // 4. Asignar permisos

        // Admin → todos
        $roleModels['Admin']->permissions()->sync(
            Permission::pluck('id')->toArray()
        );

        // Facturador
        $roleModels['Facturador']->permissions()->sync(
            Permission::whereIn('name', [
                'documents.create',
                'documents.read',
                'documents.issue',
                'documents.send',

                'partners.read',
                'partners.create',

                'products.read',
                'categories.read',
                'dashboard.view',
            ])->pluck('id')->toArray()
        );

        // Inventario
        $roleModels['Gestor de Inventario']->permissions()->sync(
            Permission::whereIn('name', [
                'products.create',
                'products.update',
                'products.read',
                'categories.read',

                'inventory.read',
                'inventory.adjust',
                'inventory.move',

                'dashboard.view',
            ])->pluck('id')->toArray()
        );

        // Contador
        $roleModels['Contador']->permissions()->sync(
            Permission::whereIn('name', [
                'documents.read',
                'payments.read',

                'reports.view',
                'reports.export',

                'dashboard.view',
            ])->pluck('id')->toArray()
        );
    }
}
