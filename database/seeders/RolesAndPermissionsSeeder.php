<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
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
            'payments.reverse',
            'receivables.read',

            // POS and cash operations
            'pos.use',
            'pos.sell',
            'pos.discount',
            'pos.override_price',
            'pos.suspend_sale',
            'pos.resume_sale',
            'pos.reprint',
            'pos.refund',
            'cash.registers.read',
            'cash.registers.manage',
            'cash.sessions.read',
            'cash.open',
            'cash.close',
            'cash.cash_in',
            'cash.cash_out',
            'cash.withdraw',
            'cash.view_expected',
            'cash.approve_difference',

            // Purchases and payables
            'purchases.create',
            'purchases.read',
            'purchases.update',
            'purchases.receive',
            'purchases.cancel',
            'purchases.return',
            'purchases.attach',
            'payables.read',
            'payables.pay',
            'payables.reverse',

            // Expenses
            'expenses.create',
            'expenses.read',
            'expenses.update',
            'expenses.pay',
            'expenses.cancel',
            'expenses.attach',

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
                'documents.update',
                'documents.issue',
                'documents.cancel',
                'documents.send',

                'payments.create',
                'payments.read',
                'receivables.read',

                'pos.use',
                'pos.sell',
                'pos.discount',
                'pos.suspend_sale',
                'pos.resume_sale',
                'pos.reprint',
                'cash.registers.read',
                'cash.open',
                'cash.close',
                'cash.cash_in',
                'cash.cash_out',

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

                'purchases.read',
                'purchases.receive',
                'purchases.return',

                'dashboard.view',
            ])->pluck('id')->toArray()
        );

        // Contador
        $roleModels['Contador']->permissions()->sync(
            Permission::whereIn('name', [
                'documents.read',
                'payments.read',
                'payments.create',
                'payments.reverse',
                'receivables.read',
                'expenses.create',
                'expenses.read',
                'expenses.update',
                'expenses.pay',
                'expenses.cancel',
                'expenses.attach',
                'purchases.create',
                'purchases.read',
                'purchases.update',
                'purchases.receive',
                'purchases.cancel',
                'purchases.return',
                'purchases.attach',
                'payables.read',
                'payables.pay',
                'payables.reverse',

                'reports.view',
                'reports.export',

                'dashboard.view',
            ])->pluck('id')->toArray()
        );
    }
}
