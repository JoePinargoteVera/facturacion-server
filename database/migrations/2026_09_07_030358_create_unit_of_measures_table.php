<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('units_of_measure', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 32)->unique();
            $table->string('name', 80);
            $table->string('symbol', 16);
            $table->string('dimension', 24);
            $table->unsignedSmallInteger('decimal_precision')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        $now = now();
        DB::table('units_of_measure')->insert([
            ['id' => '00000000-0000-0000-0000-000000000001', 'code' => 'unit', 'name' => 'Unidad', 'symbol' => 'und', 'dimension' => 'count', 'decimal_precision' => 0, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000002', 'code' => 'kg', 'name' => 'Kilogramo', 'symbol' => 'kg', 'dimension' => 'mass', 'decimal_precision' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000003', 'code' => 'g', 'name' => 'Gramo', 'symbol' => 'g', 'dimension' => 'mass', 'decimal_precision' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000004', 'code' => 'lb', 'name' => 'Libra', 'symbol' => 'lb', 'dimension' => 'mass', 'decimal_precision' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000005', 'code' => 'm', 'name' => 'Metro', 'symbol' => 'm', 'dimension' => 'length', 'decimal_precision' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000006', 'code' => 'cm', 'name' => 'Centímetro', 'symbol' => 'cm', 'dimension' => 'length', 'decimal_precision' => 2, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000007', 'code' => 'l', 'name' => 'Litro', 'symbol' => 'L', 'dimension' => 'volume', 'decimal_precision' => 3, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000008', 'code' => 'ml', 'name' => 'Mililitro', 'symbol' => 'mL', 'dimension' => 'volume', 'decimal_precision' => 2, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000009', 'code' => 'box', 'name' => 'Caja', 'symbol' => 'caja', 'dimension' => 'package', 'decimal_precision' => 0, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000010', 'code' => 'package', 'name' => 'Paquete', 'symbol' => 'paq', 'dimension' => 'package', 'decimal_precision' => 0, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000011', 'code' => 'dozen', 'name' => 'Docena', 'symbol' => 'doc', 'dimension' => 'count', 'decimal_precision' => 0, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
            ['id' => '00000000-0000-0000-0000-000000000012', 'code' => 'service', 'name' => 'Servicio', 'symbol' => 'serv', 'dimension' => 'service', 'decimal_precision' => 0, 'active' => true, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('units_of_measure');
    }
};
