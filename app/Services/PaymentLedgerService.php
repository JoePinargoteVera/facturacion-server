<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Receivable;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class PaymentLedgerService
{
    public function __construct(private ReceivableService $receivableService) {}

    /** @return Collection<int, Payment> */
    public function collect(string $companyId, array $payload, ?string $actorId): Collection
    {
        return DB::transaction(function () use ($companyId, $payload, $actorId): Collection {
            $tenderTotal = $this->sum($payload['payments'], 'amount');
            $allocationTotal = $this->sum($payload['allocations'] ?? [], 'amount');
            $allowUnapplied = (bool) ($payload['allow_unapplied'] ?? false);

            if ($allocationTotal->isGreaterThan($tenderTotal)) {
                throw new RuntimeException('Las aplicaciones no pueden superar el total cobrado.');
            }
            if (! $allowUnapplied && ! $allocationTotal->isEqualTo($tenderTotal)) {
                throw new RuntimeException('El cobro debe aplicarse por completo o marcarse como anticipo.');
            }

            $receivables = $this->lockReceivables(
                $companyId,
                collect($payload['allocations'] ?? [])->pluck('receivable_id')->all(),
            );
            $this->assertReceivables($receivables, $payload, $allocationTotal);

            $batchId = (string) Str::uuid();
            $payments = new Collection;
            foreach ($payload['payments'] as $tender) {
                $payments->push(Payment::query()->create([
                    'company_id' => $companyId,
                    'document_id' => null,
                    'partner_id' => $payload['partner_id'],
                    'batch_id' => $batchId,
                    'direction' => 'inbound',
                    'entry_type' => 'receipt',
                    'method' => $tender['method'],
                    'amount' => (string) $this->money($tender['amount']),
                    'currency' => strtoupper((string) ($payload['currency'] ?? 'USD')),
                    'reference' => $tender['reference'] ?? null,
                    'notes' => $payload['notes'] ?? null,
                    'payment_date' => $payload['payment_date'] ?? now(),
                    'created_by' => $actorId,
                ]));
            }

            $this->distributeAllocations($companyId, $payments, $receivables, $payload['allocations'] ?? []);

            return Payment::query()
                ->where('batch_id', $batchId)
                ->with(['partner', 'allocations.receivable.document', 'reversal'])
                ->orderBy('created_at')
                ->get();
        });
    }

    public function allocate(Payment $payment, array $payload): Payment
    {
        return DB::transaction(function () use ($payment, $payload): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertAllocatable($locked);

            $receivables = $this->lockReceivables(
                (string) $locked->company_id,
                collect($payload['allocations'])->pluck('receivable_id')->all(),
            );
            $requested = $this->sum($payload['allocations'], 'amount');
            $available = $this->availableAmount($locked);
            if ($requested->isGreaterThan($available)) {
                throw new RuntimeException('Las aplicaciones superan el saldo no aplicado del cobro.');
            }

            $context = [
                'partner_id' => $locked->partner_id,
                'currency' => $locked->currency,
                'allocations' => $payload['allocations'],
            ];
            $this->assertReceivables($receivables, $context, $requested);
            $this->distributeAllocations(
                (string) $locked->company_id,
                new Collection([$locked]),
                $receivables,
                $payload['allocations'],
            );

            return $locked->fresh(['partner', 'allocations.receivable.document', 'reversal']);
        });
    }

    public function reverse(Payment $payment, array $payload, ?string $actorId): Payment
    {
        return DB::transaction(function () use ($payment, $payload, $actorId): Payment {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $this->assertAllocatable($locked);

            $allocations = $locked->allocations()
                ->where('entry_type', 'application')
                ->orderBy('receivable_id')
                ->lockForUpdate()
                ->get();
            $receivables = $this->lockReceivables(
                (string) $locked->company_id,
                $allocations->pluck('receivable_id')->all(),
            );

            $reversal = Payment::query()->create([
                'company_id' => $locked->company_id,
                'document_id' => null,
                'partner_id' => $locked->partner_id,
                'batch_id' => (string) Str::uuid(),
                'direction' => 'inbound',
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
                    'receivable_id' => $allocation->receivable_id,
                    'amount' => $allocation->amount,
                    'entry_type' => 'reversal',
                    'reverses_allocation_id' => $allocation->id,
                ]);
            }
            $receivables->each(fn (Receivable $receivable) => $this->receivableService->syncReceivable($receivable));

            return $reversal->fresh(['partner', 'allocations.receivable.document', 'reversedPayment']);
        });
    }

    public function availableAmount(Payment $payment): BigDecimal
    {
        if ($payment->direction !== 'inbound' || $payment->entry_type !== 'receipt' || $payment->reversal()->exists()) {
            return BigDecimal::zero()->toScale(2);
        }

        $allocated = $this->money($payment->allocations()->where('entry_type', 'application')->sum('amount'));

        return $this->money($payment->amount)->minus($allocated)->toScale(2, RoundingMode::HalfUp);
    }

    private function distributeAllocations(
        string $companyId,
        Collection $payments,
        Collection $receivables,
        array $allocationPayloads,
    ): void {
        $paymentIndex = 0;
        $paymentRemaining = $payments->map(fn (Payment $payment): BigDecimal => $this->availableAmount($payment))->values();

        foreach ($allocationPayloads as $payload) {
            /** @var Receivable $receivable */
            $receivable = $receivables->firstWhere('id', $payload['receivable_id']);
            $remaining = $this->money($payload['amount']);
            if ($remaining->isGreaterThan($this->money($receivable->balance))) {
                throw new RuntimeException('Una aplicación supera el saldo pendiente de su cuota.');
            }

            while ($remaining->isPositive()) {
                /** @var BigDecimal|null $available */
                $available = $paymentRemaining->get($paymentIndex);
                /** @var Payment|null $payment */
                $payment = $payments->get($paymentIndex);
                if (! $available || ! $payment) {
                    throw new RuntimeException('No existe saldo de cobro suficiente para completar las aplicaciones.');
                }
                if ($available->isZero()) {
                    $paymentIndex++;

                    continue;
                }

                $amount = $available->isLessThan($remaining) ? $available : $remaining;
                PaymentAllocation::query()->create([
                    'company_id' => $companyId,
                    'payment_id' => $payment->id,
                    'receivable_id' => $receivable->id,
                    'amount' => (string) $amount,
                    'entry_type' => 'application',
                ]);
                $remaining = $remaining->minus($amount);
                $paymentRemaining->put($paymentIndex, $available->minus($amount));
            }
        }

        $receivables->each(fn (Receivable $receivable) => $this->receivableService->syncReceivable($receivable));
    }

    private function assertAllocatable(Payment $payment): void
    {
        if ($payment->direction !== 'inbound' || $payment->entry_type !== 'receipt') {
            throw new RuntimeException('Solo un cobro original puede aplicarse o reversarse.');
        }
        if ($payment->reversal()->exists()) {
            throw new RuntimeException('El cobro ya fue reversado.');
        }
    }

    private function assertReceivables(Collection $receivables, array $payload, BigDecimal $allocationTotal): void
    {
        $expectedCount = count($payload['allocations'] ?? []);
        if ($receivables->count() !== $expectedCount) {
            throw new RuntimeException('Una o más cuotas no existen o pertenecen a otra empresa.');
        }

        foreach ($receivables as $receivable) {
            if ((string) $receivable->partner_id !== (string) $payload['partner_id']) {
                throw new RuntimeException('Todas las cuotas deben pertenecer al cliente del cobro.');
            }
            if ((string) $receivable->document->currency !== strtoupper((string) ($payload['currency'] ?? 'USD'))) {
                throw new RuntimeException('La moneda del cobro no coincide con la cartera seleccionada.');
            }
            if (in_array($receivable->status, ['paid', 'cancelled'], true)) {
                throw new RuntimeException('No se puede aplicar un cobro a una cuota cerrada.');
            }
        }

        if ($allocationTotal->isNegative()) {
            throw new RuntimeException('El total aplicado no puede ser negativo.');
        }
    }

    private function lockReceivables(string $companyId, array $ids): Collection
    {
        if ($ids === []) {
            return new Collection;
        }

        return Receivable::query()
            ->where('company_id', $companyId)
            ->whereIn('id', array_values(array_unique($ids)))
            ->with('document:id,company_id,currency')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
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
