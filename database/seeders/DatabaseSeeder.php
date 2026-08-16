<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            // RoleSeeder::class,
            // PermissionSeeder::class,
            // RolePermissionSeeder::class,
            RolesAndPermissionsSeeder::class
        ]);

        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'joe manuel pinargote vera',
            'email' => 'joepinargote@gmail.com',
            'password' => Hash::make('123456')
        ]);
    }
}
