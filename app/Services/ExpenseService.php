<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\ExpenseRecurrence;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ExpenseService
{
    public function __construct(private readonly PayableService $payables) {}

    public function create(string $companyId, array $payload, ?string $actorId = null): Expense
    {
        return DB::transaction(function () use ($companyId, $payload, $actorId): Expense {
            $amounts = $this->calculateAmounts($payload['subtotal'], $payload['tax_total'] ?? '0');

            $expense = Expense::query()->create([
                'company_id' => $companyId,
                'expense_category_id' => $payload['expense_category_id'],
                'partner_id' => $payload['partner_id'] ?? null,
                'cost_center_id' => $payload['cost_center_id'] ?? null,
                'reference_number' => $payload['reference_number'] ?? null,
                'description' => $payload['description'],
                'expense_date' => $payload['expense_date'],
                'due_date' => $payload['due_date'] ?? null,
                'currency' => strtoupper((string) ($payload['currency'] ?? 'USD')),
                'subtotal' => $amounts['subtotal'],
                'tax_total' => $amounts['tax_total'],
                'total' => $amounts['total'],
                'paid_amount' => '0.00',
                'balance' => $amounts['total'],
                'status' => $this->statusFor($amounts['total'], '0.00', $payload['due_date'] ?? null),
                'notes' => $payload['notes'] ?? null,
            ]);

            if (($payload['recurrence']['enabled'] ?? false) === true) {
                ExpenseRecurrence::query()->create([
                    'company_id' => $companyId,
                    'expense_category_id' => $expense->expense_category_id,
                    'partner_id' => $expense->partner_id,
                    'cost_center_id' => $expense->cost_center_id,
                    'description' => $expense->description,
                    'frequency' => $payload['recurrence']['frequency'],
                    'interval' => $payload['recurrence']['interval'] ?? 1,
                    'due_days' => $payload['recurrence']['due_days'] ?? 0,
                    'next_run_date' => $payload['recurrence']['next_run_date'],
                    'ends_at' => $payload['recurrence']['ends_at'] ?? null,
                    'currency' => $expense->currency,
                    'subtotal' => $expense->subtotal,
                    'tax_total' => $expense->tax_total,
                    'total' => $expense->total,
                    'notes' => $expense->notes,
                    'active' => true,
                    'generated_count' => 0,
                ]);
            }

            if (BigDecimal::of((string) ($payload['paid_amount'] ?? '0'))->isPositive()) {
                $this->addPaymentLocked($expense, [
                    'amount' => $payload['paid_amount'],
                    'paid_at' => $payload['paid_at'] ?? now(),
                    'method' => $payload['payment_method'] ?? 'other',
                    'reference' => $payload['payment_reference'] ?? null,
                ], $actorId);
            }

            $this->payables->syncExpense($expense->fresh());

            return $expense->fresh($this->relations());
        });
    }

    public function update(Expense $expense, array $payload): Expense
    {
        return DB::transaction(function () use ($expense, $payload): Expense {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled' || $locked->payments()->whereNull('reversed_at')->exists()) {
                throw new RuntimeException('Solo se puede editar un gasto sin pagos activos y no anulado.');
            }

            $amounts = $this->calculateAmounts(
                $payload['subtotal'] ?? $locked->subtotal,
                $payload['tax_total'] ?? $locked->tax_total,
            );
            $locked->fill(collect($payload)->only([
                'expense_category_id', 'partner_id', 'cost_center_id', 'reference_number',
                'description', 'expense_date', 'due_date', 'currency', 'notes',
            ])->all());
            $locked->forceFill([
                ...$amounts,
                'paid_amount' => '0.00',
                'balance' => $amounts['total'],
                'status' => $this->statusFor($amounts['total'], '0.00', $payload['due_date'] ?? $locked->due_date),
            ])->save();
            $this->payables->syncExpense($locked);

            return $locked->fresh($this->relations());
        });
    }

    public function addPayment(Expense $expense, array $payload, ?string $actorId = null): ExpensePayment
    {
        return DB::transaction(function () use ($expense, $payload, $actorId): ExpensePayment {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();

            return $this->addPaymentLocked($locked, $payload, $actorId);
        });
    }

    public function reversePayment(Expense $expense, ExpensePayment $payment, string $reason, ?string $actorId = null): Expense
    {
        return DB::transaction(function () use ($expense, $payment, $reason, $actorId): Expense {
            $lockedExpense = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            $lockedPayment = ExpensePayment::query()
                ->whereKey($payment->id)
                ->where('expense_id', $lockedExpense->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->reversed_at !== null) {
                throw new RuntimeException('El pago ya fue reversado.');
            }

            $lockedPayment->forceFill([
                'reversed_at' => now(),
                'reversed_by' => $actorId,
                'reversal_reason' => $reason,
            ])->save();
            $this->syncBalance($lockedExpense);

            return $lockedExpense->fresh($this->relations());
        });
    }

    public function cancel(Expense $expense, string $reason, ?string $actorId = null): Expense
    {
        return DB::transaction(function () use ($expense, $reason, $actorId): Expense {
            $locked = Expense::query()->whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'cancelled') {
                throw new RuntimeException('El gasto ya está anulado.');
            }
            if ($locked->payments()->whereNull('reversed_at')->exists()) {
                throw new RuntimeException('Reversa los pagos activos antes de anular el gasto.');
            }

            $locked->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $actorId,
                'cancellation_reason' => $reason,
            ])->save();
            $this->payables->syncExpense($locked);

            return $locked->fresh($this->relations());
        });
    }

    public function refreshOverdue(string $companyId): void
    {
        Expense::query()
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'partial'])
            ->where('balance', '>', 0)
            ->whereDate('due_date', '<', today())
            ->update(['status' => 'overdue', 'updated_at' => now()]);
    }

    public function relations(): array
    {
        return ['category', 'partner', 'costCenter', 'payments', 'attachments', 'recurrence'];
    }

    private function addPaymentLocked(Expense $expense, array $payload, ?string $actorId): ExpensePayment
    {
        if ($expense->status === 'cancelled') {
            throw new RuntimeException('No se puede pagar un gasto anulado.');
        }

        $amount = BigDecimal::of((string) $payload['amount'])->toScale(2, RoundingMode::HalfUp);
        $balance = BigDecimal::of((string) $expense->balance)->toScale(2, RoundingMode::HalfUp);
        if (! $amount->isPositive() || $amount->isGreaterThan($balance)) {
            throw new RuntimeException('El pago debe ser positivo y no superar el saldo pendiente.');
        }

        $payment = ExpensePayment::query()->create([
            'company_id' => $expense->company_id,
            'expense_id' => $expense->id,
            'amount' => (string) $amount,
            'paid_at' => $payload['paid_at'],
            'method' => $payload['method'],
            'reference' => $payload['reference'] ?? null,
            'notes' => $payload['notes'] ?? null,
            'created_by' => $actorId,
        ]);
        $this->syncBalance($expense);

        return $payment->fresh();
    }

    private function syncBalance(Expense $expense): void
    {
        $paid = BigDecimal::of((string) $expense->payments()->whereNull('reversed_at')->sum('amount'))
            ->toScale(2, RoundingMode::HalfUp);
        $total = BigDecimal::of((string) $expense->total)->toScale(2, RoundingMode::HalfUp);
        $balance = $total->minus($paid)->toScale(2, RoundingMode::HalfUp);

        $expense->forceFill([
            'paid_amount' => (string) $paid,
            'balance' => (string) $balance,
            'status' => $this->statusFor((string) $total, (string) $paid, $expense->due_date),
        ])->save();
        $this->payables->syncExpense($expense);
    }

    private function calculateAmounts(string|int|float $subtotal, string|int|float $taxTotal): array
    {
        $subtotalDecimal = BigDecimal::of((string) $subtotal)->toScale(2, RoundingMode::HalfUp);
        $taxDecimal = BigDecimal::of((string) $taxTotal)->toScale(2, RoundingMode::HalfUp);
        if ($subtotalDecimal->isNegative() || $taxDecimal->isNegative()) {
            throw new RuntimeException('Los importes del gasto no pueden ser negativos.');
        }

        return [
            'subtotal' => (string) $subtotalDecimal,
            'tax_total' => (string) $taxDecimal,
            'total' => (string) $subtotalDecimal->plus($taxDecimal)->toScale(2, RoundingMode::HalfUp),
        ];
    }

    private function statusFor(string $total, string $paid, mixed $dueDate): string
    {
        $totalDecimal = BigDecimal::of($total);
        $paidDecimal = BigDecimal::of($paid);
        if ($paidDecimal->isGreaterThanOrEqualTo($totalDecimal)) {
            return 'paid';
        }
        if ($dueDate && now()->startOfDay()->isAfter($dueDate)) {
            return 'overdue';
        }

        return $paidDecimal->isPositive() ? 'partial' : 'pending';
    }
}
