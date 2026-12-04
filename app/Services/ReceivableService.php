<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Billing\CreditSalesPolicy;
use App\Models\Document;
use App\Models\Receivable;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ReceivableService
{
    public function createForInvoice(Document $document): void
    {
        if (
            $document->type !== 'invoice'
            || $document->sale_condition !== CreditSalesPolicy::CREDIT
            || $document->partner_id === null
            || $document->receivables()->exists()
        ) {
            return;
        }

        $total = $this->money($document->total);
        if (! $total->isPositive()) {
            throw new RuntimeException('La factura debe tener un total positivo para generar cartera.');
        }

        $schedule = $this->scheduleFor($document, $total);
        foreach ($schedule as $index => $installment) {
            Receivable::query()->create([
                'company_id' => $document->company_id,
                'document_id' => $document->id,
                'partner_id' => $document->partner_id,
                'installment_number' => $index + 1,
                'due_date' => $installment['due_date'],
                'amount' => $installment['amount'],
                'paid_amount' => '0.00',
                'balance' => $installment['amount'],
                'status' => $this->statusFor('0.00', $installment['amount'], $installment['due_date']),
            ]);
        }

        $lastDueDate = collect($schedule)->max('due_date');
        $document->forceFill([
            'due_date' => $lastDueDate,
            'paid_amount' => '0.00',
            'balance' => (string) $total,
            'payment_status' => $this->businessDate()->gt(CarbonImmutable::parse($lastDueDate)) ? 'overdue' : 'unpaid',
        ])->save();
    }

    public function syncReceivable(Receivable $receivable, ?CarbonImmutable $asOf = null): void
    {
        $applied = BigDecimal::zero()->toScale(2);
        foreach ($receivable->allocations()->get(['amount', 'entry_type']) as $allocation) {
            $amount = $this->money($allocation->amount);
            $applied = $allocation->entry_type === 'reversal'
                ? $applied->minus($amount)
                : $applied->plus($amount);
        }

        $amount = $this->money($receivable->amount);
        $credited = $this->money($receivable->creditSettlements()->where('kind', 'receivable')->sum('amount'));
        if ($applied->isNegative() || $applied->plus($credited)->isGreaterThan($amount)) {
            throw new RuntimeException('Las aplicaciones dejan un saldo de cartera inconsistente.');
        }

        $balance = $amount->minus($applied)->minus($credited)->toScale(2, RoundingMode::HalfUp);
        $receivable->forceFill([
            'paid_amount' => (string) $applied,
            'credited_amount' => (string) $credited,
            'balance' => (string) $balance,
            'status' => $this->statusFor((string) $applied->plus($credited), (string) $balance, $receivable->due_date, $asOf),
        ])->save();

        $this->syncDocument($receivable->document()->lockForUpdate()->firstOrFail(), $asOf);
    }

    public function syncDocument(Document $document, ?CarbonImmutable $asOf = null): void
    {
        $receivables = $document->receivables()->get();
        if ($receivables->isEmpty()) {
            return;
        }

        $paid = $this->money($receivables->sum('paid_amount'));
        $balance = $this->money($receivables->sum('balance'));
        $status = match (true) {
            $document->status === 'cancelled' => 'cancelled',
            $balance->isZero() => 'paid',
            $receivables->contains('status', 'overdue') => 'overdue',
            $paid->isPositive() || $receivables->sum('credited_amount') > 0 => 'partial',
            default => 'unpaid',
        };

        $document->forceFill([
            'paid_amount' => (string) $paid,
            'balance' => (string) $balance,
            'payment_status' => $status,
        ])->save();
    }

    public function refreshStatuses(string $companyId, ?CarbonImmutable $asOf = null): void
    {
        $date = $asOf ?? $this->businessDate();

        DB::transaction(function () use ($companyId, $date): void {
            Receivable::query()
                ->where('company_id', $companyId)
                ->whereNotIn('status', ['paid', 'cancelled'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(function (Receivable $receivable) use ($date): void {
                    $receivable->forceFill([
                        'status' => $this->statusFor(
                            (string) $this->money($receivable->paid_amount)->plus($receivable->credited_amount),
                            (string) $receivable->balance,
                            $receivable->due_date,
                            $date,
                        ),
                    ])->save();
                });

            Document::query()
                ->where('company_id', $companyId)
                ->whereHas('receivables')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->each(fn (Document $document) => $this->syncDocument($document, $date));
        });
    }

    public function cancelForDocument(Document $document): void
    {
        $receivables = $document->receivables()->lockForUpdate()->get();
        if ($receivables->sum(fn (Receivable $receivable): float => (float) $receivable->paid_amount) > 0) {
            throw new RuntimeException('Reversa los cobros aplicados antes de anular la factura.');
        }

        $document->receivables()->update([
            'status' => 'cancelled',
            'balance' => 0,
            'updated_at' => now(),
        ]);
        $document->forceFill([
            'paid_amount' => '0.00',
            'balance' => '0.00',
            'payment_status' => 'cancelled',
        ])->save();
    }

    public function businessDate(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('receivables.timezone', config('app.timezone')))->startOfDay();
    }

    /** @return list<array{due_date: string, amount: string}> */
    private function scheduleFor(Document $document, BigDecimal $total): array
    {
        $configured = is_array($document->payment_schedule) ? $document->payment_schedule : [];
        if ($configured === []) {
            $issueDate = CarbonImmutable::parse((string) $document->issue_date);
            $dueDate = $document->due_date
                ? CarbonImmutable::parse((string) $document->due_date)
                : $issueDate->addDays((int) $document->payment_terms_days);

            return [['due_date' => $dueDate->toDateString(), 'amount' => (string) $total]];
        }

        $sum = BigDecimal::zero()->toScale(2);
        $schedule = [];
        foreach ($configured as $installment) {
            $amount = $this->money($installment['amount'] ?? '0');
            if (! $amount->isPositive()) {
                throw new RuntimeException('Cada cuota debe tener un importe positivo.');
            }
            $sum = $sum->plus($amount);
            $schedule[] = [
                'due_date' => CarbonImmutable::parse((string) $installment['due_date'])->toDateString(),
                'amount' => (string) $amount,
            ];
        }

        if (! $sum->isEqualTo($total)) {
            throw new RuntimeException('La suma de las cuotas debe coincidir exactamente con el total de la factura.');
        }

        return $schedule;
    }

    private function statusFor(mixed $paid, mixed $balance, mixed $dueDate, ?CarbonImmutable $asOf = null): string
    {
        $paidAmount = $this->money($paid);
        $balanceAmount = $this->money($balance);
        if ($balanceAmount->isZero()) {
            return 'paid';
        }

        $date = $asOf ?? $this->businessDate();
        if ($dueDate !== null && CarbonImmutable::parse((string) $dueDate)->startOfDay()->lt($date)) {
            return 'overdue';
        }

        return $paidAmount->isPositive() ? 'partial' : 'open';
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }
}
