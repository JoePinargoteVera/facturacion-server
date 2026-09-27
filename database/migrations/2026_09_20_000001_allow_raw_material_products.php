<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("ALTER TABLE products DROP CONSTRAINT IF EXISTS products_type_check");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_type_check CHECK (type IN ('product', 'service', 'raw_material'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE products SET type = 'product' WHERE type = 'raw_material'");
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        DB::statement("ALTER TABLE products DROP CONSTRAINT IF EXISTS products_type_check");
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_type_check CHECK (type IN ('product', 'service'))");
    }
};
