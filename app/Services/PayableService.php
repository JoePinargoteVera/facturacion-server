<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Expense;
use App\Models\PartnerRole;
use App\Models\Payable;
use App\Models\Purchase;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use RuntimeException;

final class PayableService
{
    public function createForPurchase(Purchase $purchase): Payable
    {
        $existing = $purchase->payable()->first();
        if ($existing) {
            return $existing;
        }

        $total = $this->money($purchase->total);
        if (! $total->isPositive()) {
            throw new RuntimeException('La compra debe tener un total positivo para generar una cuenta por pagar.');
        }

        return Payable::query()->create([
            'company_id' => $purchase->company_id,
            'purchase_id' => $purchase->id,
            'partner_id' => $purchase->supplier_id,
            'installment_number' => 1,
            'due_date' => $purchase->due_date ?? $purchase->issue_date,
            'currency' => $purchase->currency,
            'amount' => (string) $total,
            'paid_amount' => '0.00',
            'credit_amount' => '0.00',
            'balance' => (string) $total,
            'status' => $this->statusFor('0.00', (string) $total, $purchase->due_date ?? $purchase->issue_date),
        ]);
    }

    public function syncExpense(Expense $expense): ?Payable
    {
        if (! $expense->partner_id) {
            return null;
        }

        PartnerRole::query()->firstOrCreate(
            ['partner_id' => $expense->partner_id, 'role' => 'supplier'],
            ['company_id' => $expense->company_id, 'active' => true],
        );

        $total = $this->money($expense->total);
        $paid = $this->money($expense->paid_amount);
        $cancelled = $expense->status === 'cancelled';
        $credit = $cancelled ? $total->minus($paid) : BigDecimal::zero()->toScale(2);
        $balance = $cancelled ? BigDecimal::zero()->toScale(2) : $this->money($expense->balance);

        return Payable::query()->updateOrCreate(
            ['expense_id' => $expense->id, 'installment_number' => 1],
            [
                'company_id' => $expense->company_id,
                'purchase_id' => null,
                'partner_id' => $expense->partner_id,
                'due_date' => $expense->due_date ?? $expense->expense_date,
                'currency' => $expense->currency,
                'amount' => (string) $total,
                'paid_amount' => (string) $paid,
                'credit_amount' => (string) $credit,
                'balance' => (string) $balance,
                'status' => $cancelled ? 'cancelled' : $this->statusFor((string) $paid, (string) $balance, $expense->due_date),
            ],
        );
    }

    public function syncPayable(Payable $payable, ?CarbonImmutable $asOf = null): void
    {
        if ($payable->expense_id) {
            $this->syncExpenseFromPayments($payable, $asOf);

            return;
        }

        $applied = BigDecimal::zero()->toScale(2);
        foreach ($payable->allocations()->get(['amount', 'entry_type']) as $allocation) {
            $amount = $this->money($allocation->amount);
            $applied = $allocation->entry_type === 'reversal' ? $applied->minus($amount) : $applied->plus($amount);
        }

        $amount = $this->money($payable->amount);
        $credit = $this->money($payable->credit_amount);
        $balance = $amount->minus($applied)->minus($credit)->toScale(2, RoundingMode::HalfUp);
        if ($applied->isNegative() || $balance->isNegative()) {
            throw new RuntimeException('Las aplicaciones dejan una cuenta por pagar inconsistente.');
        }

        $payable->forceFill([
            'paid_amount' => (string) $applied,
            'balance' => (string) $balance,
            'status' => $this->statusFor((string) $applied, (string) $balance, $payable->due_date, $asOf),
        ])->save();
    }

    public function applyCredit(Payable $payable, mixed $amount): void
    {
        $credit = $this->money($amount);
        if (! $credit->isPositive() || $credit->isGreaterThan($this->money($payable->balance))) {
            throw new RuntimeException('La nota de crédito debe ser positiva y no superar el saldo pendiente.');
        }
        $payable->forceFill(['credit_amount' => (string) $this->money($payable->credit_amount)->plus($credit)])->save();
        $this->syncPayable($payable);
    }

    public function cancelForPurchase(Purchase $purchase): void
    {
        $payable = $purchase->payable()->lockForUpdate()->first();
        if (! $payable) {
            return;
        }
        if ($this->money($payable->paid_amount)->isPositive()) {
            throw new RuntimeException('Reversa los pagos salientes antes de anular la compra.');
        }
        $payable->forceFill([
            'credit_amount' => $payable->amount,
            'balance' => '0.00',
            'status' => 'cancelled',
        ])->save();
    }

    public function refreshStatuses(string $companyId, ?CarbonImmutable $asOf = null): void
    {
        $date = $asOf ?? $this->businessDate();
        Payable::query()->where('company_id', $companyId)->whereNotIn('status', ['paid', 'cancelled'])
            ->orderBy('id')->lockForUpdate()->get()->each(function (Payable $payable) use ($date): void {
                $payable->forceFill(['status' => $this->statusFor(
                    (string) $payable->paid_amount,
                    (string) $payable->balance,
                    $payable->due_date,
                    $date,
                )])->save();
            });
    }

    public function businessDate(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('receivables.timezone', config('app.timezone')))->startOfDay();
    }

    private function syncExpenseFromPayments(Payable $payable, ?CarbonImmutable $asOf): void
    {
        $expense = Expense::query()->whereKey($payable->expense_id)->lockForUpdate()->firstOrFail();
        $paid = $this->money($expense->payments()->whereNull('reversed_at')->sum('amount'));
        $amount = $this->money($expense->total);
        $balance = $amount->minus($paid)->toScale(2, RoundingMode::HalfUp);
        if ($balance->isNegative()) {
            throw new RuntimeException('Los pagos superan el total del gasto.');
        }

        $status = $this->statusFor((string) $paid, (string) $balance, $expense->due_date, $asOf);
        $expense->forceFill([
            'paid_amount' => (string) $paid,
            'balance' => (string) $balance,
            'status' => $status === 'open' ? 'pending' : $status,
        ])->save();
        $payable->forceFill([
            'amount' => (string) $amount,
            'paid_amount' => (string) $paid,
            'credit_amount' => '0.00',
            'balance' => (string) $balance,
            'status' => $status,
        ])->save();
    }

    private function statusFor(mixed $paid, mixed $balance, mixed $dueDate, ?CarbonImmutable $asOf = null): string
    {
        $paidAmount = $this->money($paid);
        $balanceAmount = $this->money($balance);
        if ($balanceAmount->isZero()) {
            return 'paid';
        }
        $date = $asOf ?? $this->businessDate();
        if ($dueDate && CarbonImmutable::parse((string) $dueDate)->startOfDay()->lt($date)) {
            return 'overdue';
        }

        return $paidAmount->isPositive() ? 'partial' : 'open';
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }
}
