<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CompanySeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        DB::transaction(function (): void {
            $company = Company::query()->updateOrCreate(
                ['ruc' => '0201797321001'],
                [
                    'name' => 'VILLEGAS LOPEZ EDISON FRANKLIN',
                    'trade_name' => 'DESPENSA LOS PANAS',
                    'email' => 'despensalospanas@example.com',
                    'phone' => '0999999999',
                    'address' => 'PICHINCHA / QUITO / GUAMANI / LEOPOLDO CHAVEZ OE5-145 Y PASAJE GALVEZ',
                    'environment' => 'test',
                    'active' => true,
                ],
            );

            $admin = User::withoutGlobalScopes()->updateOrCreate(
                ['email' => 'joepinargote@gmail.com'],
                [
                    'company_id' => $company->id,
                    'name' => 'Joe Manuel Pinargote Vera',
                    'password' => Hash::make('123456'),
                    'email_verified_at' => now(),
                    'active' => true,
                ],
            );

            $adminRole = Role::withoutGlobalScopes()
                ->whereNull('company_id')
                ->whereRaw('LOWER(name) = ?', ['admin'])
                ->first();

            if ($adminRole === null) {
                $adminRole = Role::withoutGlobalScopes()->create([
                    'name' => 'Admin',
                    'description' => 'Administrador del sistema',
                    'active' => true,
                    'is_system' => true,
                ]);
            } elseif (! $adminRole->is_system || ! $adminRole->active) {
                DB::table('roles')
                    ->where('id', $adminRole->id)
                    ->update([
                        'is_system' => true,
                        'active' => true,
                        'updated_at' => now(),
                    ]);

                $adminRole->refresh();
            }

            $admin->roles()->syncWithoutDetaching([$adminRole->id]);
        });
    }
}
