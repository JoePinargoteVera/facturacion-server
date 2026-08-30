<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private array $derivedTables = [
        'document_items',
        'inventories',
        'inventory_movements',
        'product_prices',
        'product_costs',
        'sri_logs',
    ];

    public function up(): void
    {
        foreach ($this->derivedTables as $tableName) {
            if (! Schema::hasColumn($tableName, 'company_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->uuid('company_id')->nullable();
                });
            }
        }

        $this->backfillCompanyIds();
        $violations = $this->violations();
        if ($violations !== []) {
            throw new RuntimeException(
                'No se puede aplicar integridad tenant. Ejecute tenant:integrity-check. Hallazgos: '
                .json_encode($violations, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            );
        }

        $driver = DB::getDriverName();
        DB::statement('DROP INDEX IF EXISTS sku');

        if ($driver === 'pgsql') {
            foreach ($this->derivedTables as $tableName) {
                DB::statement("ALTER TABLE {$tableName} ALTER COLUMN company_id SET NOT NULL");
            }

            $this->createPostgresIndexes();
            $this->createPostgresTenantForeignKeys();

            return;
        }

        // SQLite se usa para la suite: conserva los mismos invariantes de unicidad.
        DB::statement("CREATE UNIQUE INDEX partners_tenant_identification_unique ON partners (company_id, identification_type, lower(trim(identification))) WHERE identification IS NOT NULL AND trim(identification) <> ''");
        DB::statement("CREATE UNIQUE INDEX products_tenant_sku_unique ON products (company_id, lower(trim(sku))) WHERE sku IS NOT NULL AND trim(sku) <> ''");
        Schema::table('products', fn (Blueprint $table) => $table->index(['company_id', 'active', 'name'], 'products_tenant_active_name_idx'));
        Schema::table('partners', fn (Blueprint $table) => $table->index(['company_id', 'active', 'name'], 'partners_tenant_active_name_idx'));
        Schema::table('documents', fn (Blueprint $table) => $table->index(['company_id', 'status', 'issue_date'], 'documents_tenant_status_date_idx'));
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            foreach ($this->tenantForeignKeys() as [$table, $name]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
            }

            foreach ($this->postgresIndexes() as $name => $_sql) {
                DB::statement("DROP INDEX IF EXISTS {$name}");
            }
        } else {
            DB::statement('DROP INDEX IF EXISTS partners_tenant_identification_unique');
            DB::statement('DROP INDEX IF EXISTS products_tenant_sku_unique');
            Schema::table('products', fn (Blueprint $table) => $table->dropIndex('products_tenant_active_name_idx'));
            Schema::table('partners', fn (Blueprint $table) => $table->dropIndex('partners_tenant_active_name_idx'));
            Schema::table('documents', fn (Blueprint $table) => $table->dropIndex('documents_tenant_status_date_idx'));
        }

        foreach (array_reverse($this->derivedTables) as $tableName) {
            if (Schema::hasColumn($tableName, 'company_id')) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropColumn('company_id'));
            }
        }
    }

    private function backfillCompanyIds(): void
    {
        foreach ([
            'document_items' => ['documents', 'document_id'],
            'inventories' => ['products', 'product_id'],
            'inventory_movements' => ['products', 'product_id'],
            'product_prices' => ['products', 'product_id'],
            'product_costs' => ['products', 'product_id'],
            'sri_logs' => ['documents', 'document_id'],
        ] as $child => [$parent, $foreignKey]) {
            DB::statement(
                "UPDATE {$child} SET company_id = (SELECT company_id FROM {$parent} WHERE {$parent}.id = {$child}.{$foreignKey}) WHERE company_id IS NULL",
            );
        }
    }

    /** @return array<string, int> */
    private function violations(): array
    {
        $checks = [
            'documents.partner' => 'SELECT COUNT(*) AS aggregate FROM documents c JOIN partners p ON p.id = c.partner_id WHERE c.company_id <> p.company_id',
            'products.category' => 'SELECT COUNT(*) AS aggregate FROM products c JOIN categories p ON p.id = c.category_id WHERE c.company_id <> p.company_id',
            'products.tax' => 'SELECT COUNT(*) AS aggregate FROM products c JOIN taxes p ON p.id = c.tax_id WHERE c.company_id <> p.company_id',
            'document_items.document' => 'SELECT COUNT(*) AS aggregate FROM document_items c JOIN documents p ON p.id = c.document_id WHERE c.company_id IS NULL OR c.company_id <> p.company_id',
            'document_items.product' => 'SELECT COUNT(*) AS aggregate FROM document_items c JOIN products p ON p.id = c.product_id WHERE c.company_id <> p.company_id',
            'document_items.tax' => 'SELECT COUNT(*) AS aggregate FROM document_items c JOIN taxes p ON p.id = c.tax_id WHERE c.company_id <> p.company_id',
            'payments.document' => 'SELECT COUNT(*) AS aggregate FROM payments c JOIN documents p ON p.id = c.document_id WHERE c.company_id <> p.company_id',
            'inventories.product' => 'SELECT COUNT(*) AS aggregate FROM inventories c JOIN products p ON p.id = c.product_id WHERE c.company_id IS NULL OR c.company_id <> p.company_id',
            'inventories.warehouse' => 'SELECT COUNT(*) AS aggregate FROM inventories c JOIN warehouses p ON p.id = c.warehouse_id WHERE c.company_id <> p.company_id',
            'inventory_movements.product' => 'SELECT COUNT(*) AS aggregate FROM inventory_movements c JOIN products p ON p.id = c.product_id WHERE c.company_id IS NULL OR c.company_id <> p.company_id',
            'inventory_movements.warehouse' => 'SELECT COUNT(*) AS aggregate FROM inventory_movements c JOIN warehouses p ON p.id = c.warehouse_id WHERE c.company_id <> p.company_id',
            'partners.identification_duplicate' => "SELECT COUNT(*) AS aggregate FROM (SELECT 1 FROM partners WHERE identification IS NOT NULL AND trim(identification) <> '' GROUP BY company_id, identification_type, lower(trim(identification)) HAVING COUNT(*) > 1) duplicates",
            'products.sku_duplicate' => "SELECT COUNT(*) AS aggregate FROM (SELECT 1 FROM products WHERE sku IS NOT NULL AND trim(sku) <> '' GROUP BY company_id, lower(trim(sku)) HAVING COUNT(*) > 1) duplicates",
        ];

        $violations = [];
        foreach ($checks as $name => $sql) {
            $count = (int) DB::selectOne($sql)->aggregate;
            if ($count > 0) {
                $violations[$name] = $count;
            }
        }

        return $violations;
    }

    private function createPostgresIndexes(): void
    {
        foreach ($this->postgresIndexes() as $sql) {
            DB::statement($sql);
        }
    }

    /** @return array<string, string> */
    private function postgresIndexes(): array
    {
        return [
            'partners_tenant_id_unique' => 'CREATE UNIQUE INDEX partners_tenant_id_unique ON partners (company_id, id)',
            'categories_tenant_id_unique' => 'CREATE UNIQUE INDEX categories_tenant_id_unique ON categories (company_id, id)',
            'taxes_tenant_id_unique' => 'CREATE UNIQUE INDEX taxes_tenant_id_unique ON taxes (company_id, id)',
            'products_tenant_id_unique' => 'CREATE UNIQUE INDEX products_tenant_id_unique ON products (company_id, id)',
            'warehouses_tenant_id_unique' => 'CREATE UNIQUE INDEX warehouses_tenant_id_unique ON warehouses (company_id, id)',
            'documents_tenant_id_unique' => 'CREATE UNIQUE INDEX documents_tenant_id_unique ON documents (company_id, id)',
            'expense_categories_tenant_id_unique' => 'CREATE UNIQUE INDEX expense_categories_tenant_id_unique ON expense_categories (company_id, id)',
            'cost_centers_tenant_id_unique' => 'CREATE UNIQUE INDEX cost_centers_tenant_id_unique ON cost_centers (company_id, id)',
            'expense_recurrences_tenant_id_unique' => 'CREATE UNIQUE INDEX expense_recurrences_tenant_id_unique ON expense_recurrences (company_id, id)',
            'expenses_tenant_id_unique' => 'CREATE UNIQUE INDEX expenses_tenant_id_unique ON expenses (company_id, id)',
            'partners_tenant_identification_unique' => "CREATE UNIQUE INDEX partners_tenant_identification_unique ON partners (company_id, identification_type, lower(btrim(identification))) WHERE identification IS NOT NULL AND btrim(identification) <> ''",
            'products_tenant_sku_unique' => "CREATE UNIQUE INDEX products_tenant_sku_unique ON products (company_id, lower(btrim(sku))) WHERE sku IS NOT NULL AND btrim(sku) <> ''",
            'products_tenant_active_name_idx' => 'CREATE INDEX products_tenant_active_name_idx ON products (company_id, active, name)',
            'partners_tenant_active_name_idx' => 'CREATE INDEX partners_tenant_active_name_idx ON partners (company_id, active, name)',
            'documents_tenant_status_date_idx' => 'CREATE INDEX documents_tenant_status_date_idx ON documents (company_id, status, issue_date)',
            'payments_tenant_date_idx' => 'CREATE INDEX payments_tenant_date_idx ON payments (company_id, payment_date)',
            'inventories_tenant_stock_idx' => 'CREATE INDEX inventories_tenant_stock_idx ON inventories (company_id, stock)',
            'inventory_movements_tenant_date_idx' => 'CREATE INDEX inventory_movements_tenant_date_idx ON inventory_movements (company_id, movement_date)',
        ];
    }

    private function createPostgresTenantForeignKeys(): void
    {
        $constraints = [
            ['documents', 'documents_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE SET NULL (partner_id)'],
            ['products', 'products_tenant_category_fk', '(company_id, category_id)', 'categories (company_id, id)', 'ON DELETE SET NULL (category_id)'],
            ['products', 'products_tenant_tax_fk', '(company_id, tax_id)', 'taxes (company_id, id)', 'ON DELETE SET NULL (tax_id)'],
            ['document_items', 'document_items_tenant_document_fk', '(company_id, document_id)', 'documents (company_id, id)', 'ON DELETE CASCADE'],
            ['document_items', 'document_items_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE SET NULL (product_id)'],
            ['document_items', 'document_items_tenant_tax_fk', '(company_id, tax_id)', 'taxes (company_id, id)', 'ON DELETE SET NULL (tax_id)'],
            ['payments', 'payments_tenant_document_fk', '(company_id, document_id)', 'documents (company_id, id)', 'ON DELETE CASCADE'],
            ['inventories', 'inventories_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE CASCADE'],
            ['inventories', 'inventories_tenant_warehouse_fk', '(company_id, warehouse_id)', 'warehouses (company_id, id)', 'ON DELETE CASCADE'],
            ['inventory_movements', 'inventory_movements_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE CASCADE'],
            ['inventory_movements', 'inventory_movements_tenant_warehouse_fk', '(company_id, warehouse_id)', 'warehouses (company_id, id)', 'ON DELETE CASCADE'],
            ['product_prices', 'product_prices_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE CASCADE'],
            ['product_costs', 'product_costs_tenant_product_fk', '(company_id, product_id)', 'products (company_id, id)', 'ON DELETE CASCADE'],
            ['sri_logs', 'sri_logs_tenant_document_fk', '(company_id, document_id)', 'documents (company_id, id)', 'ON DELETE CASCADE'],
            ['expense_recurrences', 'expense_recurrences_tenant_category_fk', '(company_id, expense_category_id)', 'expense_categories (company_id, id)', 'ON DELETE RESTRICT'],
            ['expense_recurrences', 'expense_recurrences_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE SET NULL (partner_id)'],
            ['expense_recurrences', 'expense_recurrences_tenant_cost_center_fk', '(company_id, cost_center_id)', 'cost_centers (company_id, id)', 'ON DELETE SET NULL (cost_center_id)'],
            ['expenses', 'expenses_tenant_category_fk', '(company_id, expense_category_id)', 'expense_categories (company_id, id)', 'ON DELETE RESTRICT'],
            ['expenses', 'expenses_tenant_partner_fk', '(company_id, partner_id)', 'partners (company_id, id)', 'ON DELETE SET NULL (partner_id)'],
            ['expenses', 'expenses_tenant_cost_center_fk', '(company_id, cost_center_id)', 'cost_centers (company_id, id)', 'ON DELETE SET NULL (cost_center_id)'],
            ['expenses', 'expenses_tenant_recurrence_fk', '(company_id, recurrence_id)', 'expense_recurrences (company_id, id)', 'ON DELETE SET NULL (recurrence_id)'],
            ['expense_payments', 'expense_payments_tenant_expense_fk', '(company_id, expense_id)', 'expenses (company_id, id)', 'ON DELETE CASCADE'],
            ['expense_attachments', 'expense_attachments_tenant_expense_fk', '(company_id, expense_id)', 'expenses (company_id, id)', 'ON DELETE CASCADE'],
        ];

        foreach ($constraints as [$table, $name, $columns, $reference, $onDelete]) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY {$columns} REFERENCES {$reference} {$onDelete} NOT VALID");
            DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$name}");
        }
    }

    /** @return list<array{string, string}> */
    private function tenantForeignKeys(): array
    {
        return [
            ['documents', 'documents_tenant_partner_fk'], ['products', 'products_tenant_category_fk'],
            ['products', 'products_tenant_tax_fk'], ['document_items', 'document_items_tenant_document_fk'],
            ['document_items', 'document_items_tenant_product_fk'], ['document_items', 'document_items_tenant_tax_fk'],
            ['payments', 'payments_tenant_document_fk'], ['inventories', 'inventories_tenant_product_fk'],
            ['inventories', 'inventories_tenant_warehouse_fk'], ['inventory_movements', 'inventory_movements_tenant_product_fk'],
            ['inventory_movements', 'inventory_movements_tenant_warehouse_fk'], ['product_prices', 'product_prices_tenant_product_fk'],
            ['product_costs', 'product_costs_tenant_product_fk'], ['sri_logs', 'sri_logs_tenant_document_fk'],
            ['expense_recurrences', 'expense_recurrences_tenant_category_fk'], ['expense_recurrences', 'expense_recurrences_tenant_partner_fk'],
            ['expense_recurrences', 'expense_recurrences_tenant_cost_center_fk'], ['expenses', 'expenses_tenant_category_fk'],
            ['expenses', 'expenses_tenant_partner_fk'], ['expenses', 'expenses_tenant_cost_center_fk'],
            ['expenses', 'expenses_tenant_recurrence_fk'], ['expense_payments', 'expense_payments_tenant_expense_fk'],
            ['expense_attachments', 'expense_attachments_tenant_expense_fk'],
        ];
    }
};
