<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        // SQLite recreates expression indexes as plain company_id indexes when
        // Laravel rebuilds products in a later migration.
        DB::statement('DROP INDEX IF EXISTS products_tenant_sku_unique');
        DB::statement("CREATE UNIQUE INDEX products_tenant_sku_unique ON products (company_id, lower(trim(sku))) WHERE sku IS NOT NULL AND trim(sku) <> ''");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS products_tenant_sku_unique');
        }
    }
};
