<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class CheckReceivablesIntegrity extends Command
{
    protected $signature = 'receivables:integrity-check {--json : Entregar el resultado en JSON}';

    protected $description = 'Verifica que cuotas, documentos, aplicaciones y reversos permanezcan reconciliados.';

    public function handle(): int
    {
        if (! Schema::hasTable('receivables') || ! Schema::hasTable('payment_allocations')) {
            $this->error('La migración de cartera aún no está aplicada.');

            return self::FAILURE;
        }

        $checks = [
            'receivables.amount_equation' => <<<'SQL'
                SELECT COUNT(*) AS aggregate
                FROM receivables r
                LEFT JOIN (
                    SELECT receivable_id,
                        COALESCE(SUM(CASE WHEN entry_type = 'application' THEN amount ELSE -amount END), 0) AS net_paid
                    FROM payment_allocations
                    GROUP BY receivable_id
                ) a ON a.receivable_id = r.id
                WHERE ABS(r.paid_amount - COALESCE(a.net_paid, 0)) > 0.005
                   OR ABS(r.balance - (r.amount - COALESCE(a.net_paid, 0))) > 0.005
                SQL,
            'documents.receivables_equation' => <<<'SQL'
                SELECT COUNT(*) AS aggregate
                FROM documents d
                JOIN (
                    SELECT document_id, SUM(paid_amount) AS paid_amount, SUM(balance) AS balance
                    FROM receivables
                    GROUP BY document_id
                ) r ON r.document_id = d.id
                WHERE ABS(d.paid_amount - r.paid_amount) > 0.005
                   OR ABS(d.balance - r.balance) > 0.005
                SQL,
            'payments.overallocated' => <<<'SQL'
                SELECT COUNT(*) AS aggregate
                FROM payments p
                LEFT JOIN (
                    SELECT payment_id, SUM(amount) AS allocated
                    FROM payment_allocations
                    WHERE entry_type = 'application'
                    GROUP BY payment_id
                ) a ON a.payment_id = p.id
                WHERE p.entry_type = 'receipt' AND COALESCE(a.allocated, 0) > p.amount
                SQL,
            'payments.reversal_mismatch' => <<<'SQL'
                SELECT COUNT(*) AS aggregate
                FROM payments reversal
                JOIN payments original ON original.id = reversal.reverses_payment_id
                WHERE reversal.entry_type <> 'reversal'
                   OR original.entry_type <> 'receipt'
                   OR reversal.company_id <> original.company_id
                   OR reversal.partner_id <> original.partner_id
                   OR reversal.amount <> original.amount
                SQL,
        ];

        $result = [];
        foreach ($checks as $name => $sql) {
            $result[$name] = (int) DB::selectOne($sql)->aggregate;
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
                ? $this->info('Ledger de cartera reconciliado.')
                : $this->error('El ledger contiene divergencias que deben corregirse.');
        }

        return $violations === [] ? self::SUCCESS : self::FAILURE;
    }
}
