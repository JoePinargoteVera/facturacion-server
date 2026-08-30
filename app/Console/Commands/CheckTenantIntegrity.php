<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckTenantIntegrity extends Command
{
    protected $signature = 'tenant:integrity-check {--json : Entregar el resultado en JSON}';

    protected $description = 'Audita duplicados y relaciones que cruzan empresas antes de aplicar constraints tenant.';

    public function handle(): int
    {
        $checks = [
            'documents.partner' => ['documents', 'SELECT COUNT(*) AS aggregate FROM documents c JOIN partners p ON p.id = c.partner_id WHERE c.company_id <> p.company_id'],
            'products.category' => ['products', 'SELECT COUNT(*) AS aggregate FROM products c JOIN categories p ON p.id = c.category_id WHERE c.company_id <> p.company_id'],
            'products.tax' => ['products', 'SELECT COUNT(*) AS aggregate FROM products c JOIN taxes p ON p.id = c.tax_id WHERE c.company_id <> p.company_id'],
            'payments.document' => ['payments', 'SELECT COUNT(*) AS aggregate FROM payments c JOIN documents p ON p.id = c.document_id WHERE c.company_id <> p.company_id'],
            'expenses.category' => ['expenses', 'SELECT COUNT(*) AS aggregate FROM expenses c JOIN expense_categories p ON p.id = c.expense_category_id WHERE c.company_id <> p.company_id'],
            'expenses.partner' => ['expenses', 'SELECT COUNT(*) AS aggregate FROM expenses c JOIN partners p ON p.id = c.partner_id WHERE c.company_id <> p.company_id'],
            'partners.identification_duplicate' => ['partners', "SELECT COUNT(*) AS aggregate FROM (SELECT 1 FROM partners WHERE identification IS NOT NULL AND trim(identification) <> '' GROUP BY company_id, identification_type, lower(trim(identification)) HAVING COUNT(*) > 1) duplicates"],
            'products.sku_duplicate' => ['products', "SELECT COUNT(*) AS aggregate FROM (SELECT 1 FROM products WHERE sku IS NOT NULL AND trim(sku) <> '' GROUP BY company_id, lower(trim(sku)) HAVING COUNT(*) > 1) duplicates"],
        ];

        if (Schema::hasColumn('inventories', 'company_id')) {
            $checks['inventories.product'] = ['inventories', 'SELECT COUNT(*) AS aggregate FROM inventories c JOIN products p ON p.id = c.product_id WHERE c.company_id IS NULL OR c.company_id <> p.company_id'];
            $checks['inventories.warehouse'] = ['inventories', 'SELECT COUNT(*) AS aggregate FROM inventories c JOIN warehouses p ON p.id = c.warehouse_id WHERE c.company_id <> p.company_id'];
        }

        if (Schema::hasTable('receivables')) {
            $checks['receivables.document'] = ['receivables', 'SELECT COUNT(*) AS aggregate FROM receivables c JOIN documents p ON p.id = c.document_id WHERE c.company_id <> p.company_id'];
            $checks['receivables.partner'] = ['receivables', 'SELECT COUNT(*) AS aggregate FROM receivables c JOIN partners p ON p.id = c.partner_id WHERE c.company_id <> p.company_id'];
            $checks['payments.partner'] = ['payments', 'SELECT COUNT(*) AS aggregate FROM payments c JOIN partners p ON p.id = c.partner_id WHERE c.company_id <> p.company_id'];
            $checks['payment_allocations.payment'] = ['payment_allocations', 'SELECT COUNT(*) AS aggregate FROM payment_allocations c JOIN payments p ON p.id = c.payment_id WHERE c.company_id <> p.company_id'];
            $checks['payment_allocations.receivable'] = ['payment_allocations', 'SELECT COUNT(*) AS aggregate FROM payment_allocations c JOIN receivables p ON p.id = c.receivable_id WHERE c.company_id <> p.company_id'];
        }

        $result = [];
        foreach ($checks as $name => [$table, $sql]) {
            if (Schema::hasTable($table)) {
                $result[$name] = (int) DB::selectOne($sql)->aggregate;
            }
        }

        $violations = array_filter($result, static fn (int $count): bool => $count > 0);
        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => $violations === [],
                'checks' => $result,
                'violations' => $violations,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Regla', 'Hallazgos'], collect($result)->map(
                fn (int $count, string $name): array => [$name, $count],
            )->values()->all());
            $violations === []
                ? $this->info('Integridad tenant verificada: no se detectaron violaciones.')
                : $this->error('Existen violaciones; no aplique la migracion hasta corregirlas.');
        }

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }
}
