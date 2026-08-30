<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckProcurementIntegrity extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'procurement:integrity-check {--json : Entregar el resultado en JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Verifica roles, compras, recepciones, cuentas por pagar, pagos salientes y espejos de gastos.';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        if (! Schema::hasTable('partner_roles') || ! Schema::hasTable('payables')) {
            $this->error('La migración de compras y cuentas por pagar aún no está aplicada.');

            return self::FAILURE;
        }

        $checks = [
            'partners.without_role' => 'SELECT COUNT(*) AS aggregate FROM partners p LEFT JOIN partner_roles r ON r.partner_id = p.id AND r.company_id = p.company_id AND r.active = true WHERE r.id IS NULL',
            'purchases.amount_equation' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM purchases p
                LEFT JOIN (
                    SELECT purchase_id, SUM(subtotal) subtotal, SUM(discount) discount_total, SUM(tax_total) tax_total, SUM(total) total
                    FROM purchase_items GROUP BY purchase_id
                ) i ON i.purchase_id = p.id
                WHERE ABS(p.subtotal - COALESCE(i.subtotal, 0)) > 0.005
                   OR ABS(p.discount_total - COALESCE(i.discount_total, 0)) > 0.005
                   OR ABS(p.tax_total - COALESCE(i.tax_total, 0)) > 0.005
                   OR ABS(p.total - COALESCE(i.total, 0)) > 0.005
                SQL,
            'purchases.receipt_once' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM (
                    SELECT i.id FROM purchase_items i
                    JOIN purchases p ON p.id = i.purchase_id
                    JOIN products product ON product.id = i.product_id AND product.type = 'product'
                    LEFT JOIN inventory_movements m ON m.reference_id = i.id AND m.reference_type = 'App\Models\PurchaseItem' AND m.type = 'in'
                    WHERE p.status IN ('received', 'partially_returned', 'returned')
                    GROUP BY i.id HAVING COUNT(m.id) <> 1
                ) violations
                SQL,
            'payables.amount_equation' => 'SELECT COUNT(*) AS aggregate FROM payables WHERE ABS(amount - paid_amount - credit_amount - balance) > 0.005 OR balance < 0 OR paid_amount < 0 OR credit_amount < 0',
            'payables.source_target' => 'SELECT COUNT(*) AS aggregate FROM payables WHERE (CASE WHEN purchase_id IS NULL THEN 0 ELSE 1 END) + (CASE WHEN expense_id IS NULL THEN 0 ELSE 1 END) <> 1',
            'expenses.payable_mirror' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM expenses e
                JOIN payables p ON p.expense_id = e.id
                WHERE e.partner_id IS NOT NULL AND (
                    e.company_id <> p.company_id OR e.partner_id <> p.partner_id
                    OR ABS(e.total - p.amount) > 0.005 OR ABS(e.paid_amount - p.paid_amount) > 0.005
                    OR ABS(e.balance - p.balance) > 0.005
                )
                SQL,
            'allocations.exactly_one_target' => 'SELECT COUNT(*) AS aggregate FROM payment_allocations WHERE (CASE WHEN receivable_id IS NULL THEN 0 ELSE 1 END) + (CASE WHEN payable_id IS NULL THEN 0 ELSE 1 END) <> 1',
            'payments.direction_type' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM payments
                WHERE (direction = 'inbound' AND entry_type NOT IN ('receipt', 'reversal'))
                   OR (direction = 'outbound' AND entry_type NOT IN ('disbursement', 'reversal'))
                SQL,
            'payments.outgoing_overallocated' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM payments p
                LEFT JOIN (
                    SELECT payment_id, SUM(amount) allocated FROM payment_allocations
                    WHERE entry_type = 'application' GROUP BY payment_id
                ) a ON a.payment_id = p.id
                WHERE p.direction = 'outbound' AND p.entry_type = 'disbursement' AND COALESCE(a.allocated, 0) > p.amount
                SQL,
            'tenant.cross_company' => <<<'SQL'
                SELECT COUNT(*) AS aggregate FROM payables p
                JOIN partners partner ON partner.id = p.partner_id
                WHERE p.company_id <> partner.company_id
                SQL,
        ];

        $result = [];
        foreach ($checks as $name => $sql) {
            $row = DB::select($sql);
            $result[$name] = isset($row[0]) ? (int) $row[0]->aggregate : 0;
        }
        $violations = array_filter($result, static fn (int $count): bool => $count > 0);

        if ($this->option('json')) {
            $this->line((string) json_encode(['ok' => $violations === [], 'checks' => $result, 'violations' => $violations], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Regla', 'Hallazgos'], collect($result)->map(fn (int $count, string $name): array => [$name, $count])->values()->all());
            $violations === [] ? $this->info('Compras y cuentas por pagar reconciliadas.') : $this->error('Se encontraron divergencias en la Fase 4.');
        }

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }
}
