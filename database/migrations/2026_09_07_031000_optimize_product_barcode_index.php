<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('products')
            ->whereNotNull('barcode')
            ->update(['barcode' => DB::raw("NULLIF(TRIM(barcode), '')")]);

        DB::statement('DROP INDEX IF EXISTS products_tenant_barcode_unique');
        DB::statement('CREATE UNIQUE INDEX products_tenant_barcode_unique ON products (company_id, barcode) WHERE barcode IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS products_tenant_barcode_unique');
        DB::statement("CREATE UNIQUE INDEX products_tenant_barcode_unique ON products (company_id, barcode) WHERE barcode IS NOT NULL AND trim(barcode) <> ''");
    }
};
