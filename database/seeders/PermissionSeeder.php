<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            // Invoices
            ['name' => 'create_invoices'],
            ['name' => 'view_invoices'],
            ['name' => 'edit_invoices'],
            ['name' => 'delete_invoices'],

            // Products
            ['name' => 'create_products'],
            ['name' => 'view_products'],
            ['name' => 'edit_products'],
            ['name' => 'delete_products'],

            // Users
            ['name' => 'create_users'],
            ['name' => 'view_users'],
            ['name' => 'edit_users'],
            ['name' => 'delete_users'],

            // Reports
            ['name' => 'view_reports'],
            ['name' => 'export_reports'],

            // Settings
            ['name' => 'view_settings'],
            ['name' => 'edit_settings'],
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate($permission);
        }
    }
}
