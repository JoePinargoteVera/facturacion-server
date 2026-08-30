<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ExpensePayment;
use App\Models\Payable;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class OutgoingPaymentLedgerService
{
    public function __construct(private PayableService $payables) {}

    /** @return Collection<int, Payment> */
    public function pay(string $companyId, array $payload, ?string $actorId): Collection
    {
        return DB::transaction(function () use ($companyId, $payload, $actorId): Collection {
            $tenderTotal = $this->sum($payload['payments'], 'amount');
            $allocationTotal = $this->sum($payload['allocations'] ?? [], 'amount');
            if ($allocationTotal->isGreaterThan($tenderTotal)) {
                throw new RuntimeException('Las aplicaciones no pueden superar el total pagado.');
            }
            if (! ($payload['allow_unapplied'] ?? false) && ! $allocationTotal->isEqualTo($tenderTotal)) {
                throw new RuntimeException('El pago debe aplicarse por completo o marcarse como anticipo.');
            }

            $payables = $this->lockPayables($companyId, collect($payload['allocations'] ?? [])->pluck('payable_id')->all());
            $this->assertPayables($payables, $payload);
            $batchId = (string) Str::uuid();
            $payments = new Collection;
            foreach ($payload['payments'] as $tender) {
                $payments->push(Payment::query()->create([
                    'company_id' => $companyId,
                    'document_id' => null,
                    'partner_id' => $payload['partner_id'],
                    'batch_id' => $batchId,
                    'direction' => 'outbound',
                    'entry_type' => 'disbursement',
                    'method' => $tender['method'],
                    'amount' => (string) $this->money($tender['amount']),
                    'currency' => strtoupper((string) ($payload['currency'] ?? 'USD')),
                    'reference' => $tender['reference'] ?? null,
                    'notes' => $payload['notes'] ?? null,
                    'payment_date' => $payload['payment_date'],
                    'created_by' => $actorId,
                ]));
            }
            $this->distribute($companyId, $payments, $payables, $payload['allocations'] ?? [], $actorId);

            return Payment::query()->where('batch_id', $batchId)->with($this->relations())->orderBy('created_at')->get();
        });
    }

    public function allocate(Payment $payment, array $payload, ?string $actorId): Payment
    {
        return DB::transaction(function () use ($payment, $payload, $actorId): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertAllocatable($locked);
            $requested = $this->sum($payload['allocations'], 'amount');
            if ($requested->isGreaterThan($this->availableAmount($locked))) {
                throw new RuntimeException('Las aplicaciones superan el anticipo disponible.');
            }
            $payables = $this->lockPayables((string) $locked->company_id, collect($payload['allocations'])->pluck('payable_id')->all());
            $context = ['partner_id' => $locked->partner_id, 'currency' => $locked->currency, 'allocations' => $payload['allocations']];
            $this->assertPayables($payables, $context);
            $this->distribute((string) $locked->company_id, new Collection([$locked]), $payables, $payload['allocations'], $actorId);

            return $locked->fresh($this->relations());
        });
    }

    public function reverse(Payment $payment, array $payload, ?string $actorId): Payment
    {
        return DB::transaction(function () use ($payment, $payload, $actorId): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertAllocatable($locked);
            $allocations = $locked->allocations()->where('entry_type', 'application')->orderBy('payable_id')->lockForUpdate()->get();
            $payables = $this->lockPayables((string) $locked->company_id, $allocations->pluck('payable_id')->filter()->all());

            $reversal = Payment::query()->create([
                'company_id' => $locked->company_id,
                'document_id' => null,
                'partner_id' => $locked->partner_id,
                'batch_id' => (string) Str::uuid(),
                'direction' => 'outbound',
                'entry_type' => 'reversal',
                'method' => $locked->method,
                'amount' => $locked->amount,
                'currency' => $locked->currency,
                'reference' => $payload['reference'] ?? 'REV-'.substr((string) $locked->id, 0, 12),
                'notes' => trim((string) $payload['reason']),
                'payment_date' => $payload['payment_date'] ?? now(),
                'created_by' => $actorId,
                'reverses_payment_id' => $locked->id,
            ]);

            foreach ($allocations as $allocation) {
                PaymentAllocation::query()->create([
                    'company_id' => $locked->company_id,
                    'payment_id' => $reversal->id,
                    'payable_id' => $allocation->payable_id,
                    'receivable_id' => null,
                    'amount' => $allocation->amount,
                    'entry_type' => 'reversal',
                    'reverses_allocation_id' => $allocation->id,
                ]);
                ExpensePayment::query()->where('ledger_allocation_id', $allocation->id)->whereNull('reversed_at')->update([
                    'reversed_at' => now(), 'reversed_by' => $actorId,
                    'reversal_reason' => trim((string) $payload['reason']), 'updated_at' => now(),
                ]);
            }
            $payables->each(fn (Payable $payable) => $this->payables->syncPayable($payable));

            return $reversal->fresh([...$this->relations(), 'reversedPayment']);
        });
    }

    public function availableAmount(Payment $payment): BigDecimal
    {
        if ($payment->direction !== 'outbound' || $payment->entry_type !== 'disbursement' || $payment->reversal()->exists()) {
            return BigDecimal::zero()->toScale(2);
        }

        return $this->money($payment->amount)
            ->minus($this->money($payment->allocations()->where('entry_type', 'application')->sum('amount')))
            ->toScale(2, RoundingMode::HalfUp);
    }

    private function distribute(string $companyId, Collection $payments, Collection $payables, array $rows, ?string $actorId): void
    {
        $paymentIndex = 0;
        $remainingByPayment = $payments->map(fn (Payment $payment) => $this->availableAmount($payment))->values();
        foreach ($rows as $row) {
            /** @var Payable $payable */
            $payable = $payables->firstWhere('id', $row['payable_id']);
            $remaining = $this->money($row['amount']);
            if ($remaining->isGreaterThan($this->money($payable->balance))) {
                throw new RuntimeException('Una aplicación supera el saldo pendiente de la obligación.');
            }
            while ($remaining->isPositive()) {
                /** @var BigDecimal|null $available */
                $available = $remainingByPayment->get($paymentIndex);
                /** @var Payment|null $payment */
                $payment = $payments->get($paymentIndex);
                if (! $available || ! $payment) {
                    throw new RuntimeException('No existe saldo suficiente para completar las aplicaciones.');
                }
                if ($available->isZero()) {
                    $paymentIndex++;

                    continue;
                }
                $amount = $available->isLessThan($remaining) ? $available : $remaining;
                $allocation = PaymentAllocation::query()->create([
                    'company_id' => $companyId,
                    'payment_id' => $payment->id,
                    'receivable_id' => null,
                    'payable_id' => $payable->id,
                    'amount' => (string) $amount,
                    'entry_type' => 'application',
                ]);
                if ($payable->expense_id) {
                    ExpensePayment::query()->create([
                        'company_id' => $companyId,
                        'expense_id' => $payable->expense_id,
                        'amount' => (string) $amount,
                        'paid_at' => $payment->payment_date,
                        'method' => $payment->method,
                        'reference' => $payment->reference,
                        'notes' => $payment->notes,
                        'created_by' => $actorId,
                        'ledger_payment_id' => $payment->id,
                        'ledger_allocation_id' => $allocation->id,
                    ]);
                }
                $remaining = $remaining->minus($amount);
                $remainingByPayment->put($paymentIndex, $available->minus($amount));
            }
        }
        $payables->each(fn (Payable $payable) => $this->payables->syncPayable($payable));
    }

    private function assertAllocatable(Payment $payment): void
    {
        if ($payment->direction !== 'outbound' || $payment->entry_type !== 'disbursement') {
            throw new RuntimeException('Solo un pago saliente original puede aplicarse o reversarse.');
        }
        if ($payment->reversal()->exists()) {
            throw new RuntimeException('El pago saliente ya fue reversado.');
        }
    }

    private function assertPayables(Collection $payables, array $payload): void
    {
        if ($payables->count() !== count($payload['allocations'] ?? [])) {
            throw new RuntimeException('Una o más obligaciones no existen o pertenecen a otra empresa.');
        }
        foreach ($payables as $payable) {
            if ((string) $payable->partner_id !== (string) $payload['partner_id']) {
                throw new RuntimeException('Todas las obligaciones deben pertenecer al proveedor del pago.');
            }
            if ((string) $payable->currency !== strtoupper((string) ($payload['currency'] ?? 'USD'))) {
                throw new RuntimeException('La moneda del pago no coincide con la obligación.');
            }
            if (in_array($payable->status, ['paid', 'cancelled'], true)) {
                throw new RuntimeException('No se puede pagar una obligación cerrada.');
            }
        }
    }

    private function lockPayables(string $companyId, array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return Payable::query()->where('company_id', $companyId)->whereIn('id', array_values(array_unique($ids)))
            ->with(['purchase:id,company_id,number', 'expense:id,company_id,reference_number,description'])
            ->orderBy('id')->lockForUpdate()->get();
    }

    private function relations(): array
    {
        return ['partner:id,name,identification', 'allocations.payable.purchase', 'allocations.payable.expense', 'reversal'];
    }

    private function sum(array $rows, string $field): BigDecimal
    {
        $sum = BigDecimal::zero()->toScale(2);
        foreach ($rows as $row) {
            $sum = $sum->plus($this->money($row[$field]));
        }

        return $sum;
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }
}
