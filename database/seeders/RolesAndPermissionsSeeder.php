<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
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
            'promotions.read',
            'promotions.manage',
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
            $permission = Permission::query()->firstOrNew(['name' => $perm]);
            if (! $permission->exists) {
                $permission->id = (string) Str::uuid();
            }
            $permission->description = $this->permissionDescription($perm);
            $permission->active = true;
            $permission->save();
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
            $roleModels[$roleName] = Role::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => null, 'name' => $roleName],
                [
                    'id' => (string) Str::uuid(),
                    'active' => true,
                    'is_system' => true,
                ]
            );

            DB::table('roles')
                ->where('id', $roleModels[$roleName]->id)
                ->update([
                    'company_id' => null,
                    'active' => true,
                    'is_system' => true,
                    'updated_at' => now(),
                ]);
            $roleModels[$roleName]->refresh();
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

    private function permissionDescription(string $permission): string
    {
        $specific = [
            'users.assign_roles' => 'Asigna o cambia los perfiles de acceso de los usuarios.',
            'products.update_price' => 'Modifica los precios del catálogo de productos y servicios.',
            'products.update_cost' => 'Modifica los costos registrados de productos y materias primas.',
            'inventory.adjust' => 'Registra ajustes de existencias en las bodegas.',
            'inventory.move' => 'Transfiere existencias entre bodegas.',
            'documents.issue' => 'Emite facturas y otros comprobantes con su secuencial fiscal.',
            'documents.send' => 'Envía comprobantes electrónicos al SRI.',
            'payments.reverse' => 'Revierte cobros registrados y sus movimientos asociados.',
            'pos.use' => 'Permite ingresar y trabajar en la pantalla Punto de venta.',
            'pos.sell' => 'Completa y cobra ventas desde Punto de venta.',
            'pos.discount' => 'Aplica descuentos manuales a las líneas de una venta en Punto de venta.',
            'promotions.read' => 'Consulta las promociones configuradas y vigentes.',
            'promotions.manage' => 'Crea, modifica, activa o desactiva promociones.',
            'pos.override_price' => 'Cambia el precio de servicios durante una venta en Punto de venta.',
            'pos.suspend_sale' => 'Guarda una venta pendiente para continuarla después en Punto de venta.',
            'pos.resume_sale' => 'Recupera ventas suspendidas en Punto de venta.',
            'pos.reprint' => 'Reimprime tickets y consulta el RIDE desde Punto de venta.',
            'pos.refund' => 'Procesa devoluciones de ventas desde Punto de venta.',
            'cash.registers.read' => 'Consulta las cajas configuradas en Administración.',
            'cash.registers.manage' => 'Crea y modifica cajas en Administración.',
            'cash.sessions.read' => 'Consulta los turnos y arqueos de caja.',
            'cash.open' => 'Abre un turno operativo en Punto de venta.',
            'cash.close' => 'Cierra y arquea un turno en Punto de venta.',
            'cash.cash_in' => 'Registra ingresos manuales de efectivo durante un turno.',
            'cash.cash_out' => 'Registra egresos manuales de efectivo durante un turno.',
            'cash.withdraw' => 'Registra retiros de efectivo de una caja.',
            'cash.view_expected' => 'Muestra el efectivo esperado al realizar el arqueo de caja.',
            'cash.approve_difference' => 'Aprueba diferencias encontradas al cerrar una caja.',
            'purchases.receive' => 'Recibe una compra y actualiza las existencias en bodega.',
            'purchases.return' => 'Registra devoluciones de compras a proveedores.',
            'purchases.attach' => 'Adjunta documentos de respaldo a las compras.',
            'payables.pay' => 'Registra pagos de cuentas por pagar a proveedores.',
            'payables.reverse' => 'Revierte pagos registrados a proveedores.',
            'expenses.pay' => 'Registra el pago de un gasto.',
            'expenses.attach' => 'Adjunta documentos de respaldo a los gastos.',
            'reports.view' => 'Consulta los reportes operativos, comerciales y financieros.',
            'reports.export' => 'Exporta los reportes disponibles.',
            'sri.resend' => 'Reenvía al SRI un comprobante que requiere otro intento.',
            'sri.check_status' => 'Consulta en el SRI el estado de un comprobante electrónico.',
            'dashboard.view' => 'Consulta el panel principal y sus indicadores.',
            'audit_logs.read' => 'Consulta el historial de acciones y cambios del sistema.',
        ];

        if (isset($specific[$permission])) {
            return $specific[$permission];
        }

        [$entity, $action] = explode('.', $permission, 2);
        $entities = [
            'users' => 'usuarios', 'roles' => 'perfiles', 'permissions' => 'permisos',
            'partners' => 'clientes y proveedores', 'categories' => 'categorías',
            'products' => 'productos', 'inventory' => 'inventario', 'documents' => 'facturas',
            'payments' => 'cobros', 'receivables' => 'cuentas por cobrar',
            'purchases' => 'compras', 'payables' => 'cuentas por pagar', 'expenses' => 'gastos',
            'settings' => 'configuración', 'sri' => 'comprobantes ante el SRI',
        ];
        $actions = [
            'create' => 'Crea', 'read' => 'Consulta', 'update' => 'Modifica', 'delete' => 'Elimina',
            'cancel' => 'Anula', 'reverse' => 'Revierte', 'pay' => 'Registra pagos de',
            'send' => 'Envía',
        ];

        return sprintf('%s %s en el módulo correspondiente.', $actions[$action] ?? 'Gestiona', $entities[$entity] ?? $entity);
    }
}
