<?php

namespace Database\Seeders;

use App\Models\Company;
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
            RolesAndPermissionsSeeder::class,
        ]);

        // User::factory(10)->create();

        $company = Company::factory()->create([
            // 'id' => (string) Str::uuid(),
            'name' => 'VILLEGAS LOPEZ EDISON FRANKLIN',
            'trade_name' => 'DESPENSA LOS PANAS',
            'ruc' => '0201797321001',
            'email' => fake()->companyEmail(),
            'phone' => fake()->phoneNumber(),
            'address' => 'PICHINCHA / QUITO / GUAMANÍ / LEOPOLDO CHAVEZ OE5-145 Y PASAJE GALVEZ',
            'environment' => 'test',
        ]);

        User::factory()->create([
            'name' => 'joe manuel pinargote vera',
            'company_id' => $company->id,
            'email' => 'joepinargote@gmail.com',
            'password' => Hash::make('123456'),
        ]);
    }
}
