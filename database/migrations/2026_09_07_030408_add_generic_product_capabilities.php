<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const UNIT_ID = '00000000-0000-0000-0000-000000000001';

    private const SERVICE_ID = '00000000-0000-0000-0000-000000000012';

    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->uuid('base_unit_id')->default(self::UNIT_ID);
            $table->boolean('track_inventory')->default(true);
            $table->boolean('allow_fractional_quantity')->default(false);
            $table->boolean('track_batches')->default(false);
            $table->boolean('track_expiration')->default(false);
            $table->boolean('track_serial_numbers')->default(false);
            $table->foreign('base_unit_id')->references('id')->on('units_of_measure')->restrictOnDelete();
        });

        DB::table('products')->where('type', 'service')->update([
            'base_unit_id' => self::SERVICE_ID,
            'track_inventory' => false,
        ]);

        $this->changeDecimalColumns();
        $this->createIndexesAndConstraints();
    }

    public function down(): void
    {
        if ($this->hasFractionalInventory()) {
            throw new RuntimeException('No se puede revertir el modelo genérico mientras existan cantidades fraccionarias.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE inventories DROP CONSTRAINT IF EXISTS inventories_quantities_valid');
            DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_service_inventory_valid');
        }
        DB::statement('DROP INDEX IF EXISTS products_tenant_barcode_unique');
        DB::statement('DROP INDEX IF EXISTS inventories_default_warehouse_unique');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropForeign(['base_unit_id']);
            $table->dropColumn([
                'base_unit_id', 'track_inventory', 'allow_fractional_quantity',
                'track_batches', 'track_expiration', 'track_serial_numbers',
            ]);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE inventories ALTER COLUMN stock TYPE integer USING stock::integer');
            DB::statement('ALTER TABLE inventories ALTER COLUMN reserved_stock TYPE integer USING reserved_stock::integer');
            DB::statement('ALTER TABLE inventories ALTER COLUMN min_stock TYPE integer USING min_stock::integer');
            DB::statement('ALTER TABLE inventory_movements ALTER COLUMN quantity TYPE numeric(12,2) USING quantity::numeric(12,2)');
            DB::statement('ALTER TABLE inventory_movements ALTER COLUMN quantity_before TYPE integer USING quantity_before::integer');
            DB::statement('ALTER TABLE inventory_movements ALTER COLUMN quantity_after TYPE integer USING quantity_after::integer');
            DB::statement('ALTER TABLE purchase_items ALTER COLUMN quantity TYPE numeric(18,4) USING quantity::numeric(18,4)');
            DB::statement('ALTER TABLE purchase_items ALTER COLUMN returned_quantity TYPE numeric(18,4) USING returned_quantity::numeric(18,4)');
            DB::statement('ALTER TABLE purchase_return_items ALTER COLUMN quantity TYPE numeric(18,4) USING quantity::numeric(18,4)');
            DB::statement('ALTER TABLE product_prices ALTER COLUMN price TYPE numeric(12,2) USING price::numeric(12,2)');
            DB::statement('ALTER TABLE product_costs ALTER COLUMN cost TYPE numeric(12,2) USING cost::numeric(12,2)');
        }
    }

    private function changeDecimalColumns(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            foreach ([
                'inventories.stock', 'inventories.reserved_stock', 'inventories.min_stock',
                'inventory_movements.quantity', 'inventory_movements.quantity_before', 'inventory_movements.quantity_after',
                'purchase_items.quantity', 'purchase_items.returned_quantity', 'purchase_return_items.quantity',
                'product_prices.price', 'product_costs.cost',
            ] as $column) {
                [$table, $name] = explode('.', $column);
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$name} TYPE numeric(18,6) USING {$name}::numeric(18,6)");
            }

            return;
        }

        Schema::table('inventories', function (Blueprint $table): void {
            $table->decimal('stock', 18, 6)->default(0)->change();
            $table->decimal('reserved_stock', 18, 6)->default(0)->change();
            $table->decimal('min_stock', 18, 6)->nullable()->change();
        });
        Schema::table('inventory_movements', function (Blueprint $table): void {
            $table->decimal('quantity', 18, 6)->change();
            $table->decimal('quantity_before', 18, 6)->nullable()->change();
            $table->decimal('quantity_after', 18, 6)->nullable()->change();
        });
        Schema::table('purchase_items', function (Blueprint $table): void {
            $table->decimal('quantity', 18, 6)->change();
            $table->decimal('returned_quantity', 18, 6)->default(0)->change();
        });
        Schema::table('purchase_return_items', fn (Blueprint $table) => $table->decimal('quantity', 18, 6)->change());
        Schema::table('product_prices', fn (Blueprint $table) => $table->decimal('price', 18, 6)->change());
        Schema::table('product_costs', fn (Blueprint $table) => $table->decimal('cost', 18, 6)->change());
    }

    private function createIndexesAndConstraints(): void
    {
        DB::statement("CREATE UNIQUE INDEX products_tenant_barcode_unique ON products (company_id, barcode) WHERE barcode IS NOT NULL AND trim(barcode) <> ''");
        DB::statement('CREATE UNIQUE INDEX inventories_default_warehouse_unique ON inventories (product_id) WHERE warehouse_id IS NULL');

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE inventories ADD CONSTRAINT inventories_quantities_valid CHECK (stock >= 0 AND reserved_stock >= 0 AND reserved_stock <= stock AND (min_stock IS NULL OR min_stock >= 0)) NOT VALID');
        DB::statement('ALTER TABLE inventories VALIDATE CONSTRAINT inventories_quantities_valid');
        DB::statement("ALTER TABLE products ADD CONSTRAINT products_service_inventory_valid CHECK (type <> 'service' OR track_inventory = false) NOT VALID");
        DB::statement('ALTER TABLE products VALIDATE CONSTRAINT products_service_inventory_valid');
    }

    private function hasFractionalInventory(): bool
    {
        return DB::table('inventories')
            ->whereRaw('stock != CAST(stock AS INTEGER)')
            ->orWhereRaw('reserved_stock != CAST(reserved_stock AS INTEGER)')
            ->orWhereRaw('COALESCE(min_stock, 0) != CAST(COALESCE(min_stock, 0) AS INTEGER)')
            ->exists();
    }
};
