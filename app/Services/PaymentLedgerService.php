<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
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

    /**
     * Registra el desglose real de un cobro POS sobre un documento ya emitido.
     *
     * @param  list<array<string, mixed>>  $tenders
     * @return Collection<int, Payment>
     */
    public function collectForDocument(
        Document $document,
        array $tenders,
        mixed $expectedAmount,
        string $cashSessionId,
        ?string $actorId,
        bool $keepExcessAsAdvance = false,
    ): Collection {
        return DB::transaction(function () use ($document, $tenders, $expectedAmount, $cashSessionId, $actorId, $keepExcessAsAdvance): Collection {
            $locked = Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($locked->payments()->where('entry_type', 'receipt')->exists()) {
                throw new RuntimeException('La venta ya tiene un cobro POS registrado.');
            }

            $expected = $this->money($expectedAmount);
            $total = $this->sum($tenders, 'amount');
            if (! $total->isEqualTo($expected)) {
                throw new RuntimeException('La suma de los medios de pago no coincide con el importe a cobrar.');
            }

            $methodIds = collect($tenders)->pluck('payment_method_id')->map(fn (mixed $id): string => (string) $id)->unique();
            $methods = PaymentMethod::query()
                ->where('company_id', $locked->company_id)
                ->where('active', true)
                ->whereIn('id', $methodIds)
                ->get()
                ->keyBy(fn (PaymentMethod $method): string => (string) $method->id);
            if ($methods->count() !== $methodIds->count()) {
                throw new RuntimeException('Uno de los medios de pago no existe, está inactivo o pertenece a otra empresa.');
            }

            $batchId = (string) Str::uuid();
            $payments = new Collection;
            foreach ($tenders as $tender) {
                /** @var PaymentMethod $method */
                $method = $methods->get((string) $tender['payment_method_id']);
                $amount = $this->money($tender['amount']);
                if (! $amount->isPositive()) {
                    throw new RuntimeException('Cada componente del cobro debe ser mayor que cero.');
                }

                $reference = trim((string) ($tender['reference'] ?? '')) ?: null;
                if ($method->requires_reference && $reference === null) {
                    throw new RuntimeException("{$method->name} requiere una referencia.");
                }

                $received = array_key_exists('received_amount', $tender)
                    ? $this->money($tender['received_amount'])
                    : $amount;
                if ($received->isLessThan($amount)) {
                    throw new RuntimeException('El importe recibido no puede ser menor al importe aplicado.');
                }
                $change = $method->affects_cash
                    ? ($keepExcessAsAdvance
                        ? BigDecimal::zero()->toScale(2)
                        : $received->minus($amount)->toScale(2, RoundingMode::HalfUp))
                    : BigDecimal::zero()->toScale(2);
                $excess = $received->minus($amount)->toScale(2, RoundingMode::HalfUp);
                if ($keepExcessAsAdvance && $excess->isPositive() && $locked->partner_id === null) {
                    throw new RuntimeException('Para conservar la diferencia debes seleccionar un cliente.');
                }

                $payments->push(Payment::query()->create([
                    'company_id' => $locked->company_id,
                    'document_id' => $locked->id,
                    'partner_id' => $locked->partner_id,
                    'batch_id' => $batchId,
                    'direction' => 'inbound',
                    'entry_type' => 'receipt',
                    'method' => $method->type,
                    'payment_method_id' => $method->id,
                    'cash_session_id' => $cashSessionId,
                    'amount' => (string) $amount,
                    'received_amount' => (string) ($keepExcessAsAdvance ? $amount : $received),
                    'change_amount' => (string) $change,
                    'currency' => $locked->currency,
                    'reference' => $reference,
                    'payment_date' => now(),
                    'created_by' => $actorId,
                ]));

                if ($keepExcessAsAdvance && $excess->isPositive()) {
                    $payments->push(Payment::query()->create([
                        'company_id' => $locked->company_id,
                        'document_id' => null,
                        'partner_id' => $locked->partner_id,
                        'batch_id' => $batchId,
                        'direction' => 'inbound',
                        'entry_type' => 'receipt',
                        'method' => $method->type,
                        'payment_method_id' => $method->id,
                        'cash_session_id' => $cashSessionId,
                        'amount' => (string) $excess,
                        'received_amount' => (string) $excess,
                        'change_amount' => '0.00',
                        'currency' => $locked->currency,
                        'reference' => $reference,
                        'notes' => "Saldo a favor generado en la venta {$locked->number}",
                        'payment_date' => now(),
                        'created_by' => $actorId,
                    ]));
                }
            }

            $receivables = $locked->receivables()->orderBy('installment_number')->lockForUpdate()->get();
            if ($receivables->isNotEmpty() && $expected->isPositive()) {
                $remaining = $expected;
                $allocations = [];
                foreach ($receivables as $receivable) {
                    if (! $remaining->isPositive()) {
                        break;
                    }
                    $available = $this->money($receivable->balance);
                    $amount = $available->isLessThan($remaining) ? $available : $remaining;
                    if ($amount->isPositive()) {
                        $allocations[] = ['receivable_id' => $receivable->id, 'amount' => (string) $amount];
                        $remaining = $remaining->minus($amount);
                    }
                }
                if ($remaining->isPositive()) {
                    throw new RuntimeException('El cobro supera el saldo de cartera de la venta.');
                }
                $this->distributeAllocations(
                    (string) $locked->company_id,
                    $payments->filter(fn (Payment $payment): bool => $payment->document_id !== null)->values(),
                    $receivables,
                    $allocations,
                );
            }

            return Payment::query()
                ->where('batch_id', $batchId)
                ->with(['paymentMethod', 'partner', 'allocations.receivable.document'])
                ->orderBy('created_at')
                ->get();
        });
    }

    /** @return Collection<int, Payment> */
    public function creditsForPartner(string $companyId, string $partnerId): Collection
    {
        return Payment::query()
            ->where('company_id', $companyId)
            ->where('partner_id', $partnerId)
            ->whereNull('document_id')
            ->where('direction', 'inbound')
            ->where('entry_type', 'receipt')
            ->whereDoesntHave('reversal')
            ->with(['paymentMethod', 'partner', 'allocations.document', 'allocations.receivable.document', 'reversal'])
            ->oldest('payment_date')
            ->get()
            ->filter(fn (Payment $payment): bool => $this->availableAmount($payment)->isPositive())
            ->values();
    }

    /**
     * @param  list<array{payment_id: string, amount: mixed}>  $rows
     * @return Collection<int, Payment>
     */
    public function applyCreditsToDocument(Document $document, array $rows): Collection
    {
        if ($rows === []) {
            return new Collection;
        }

        return DB::transaction(function () use ($document, $rows): Collection {
            $lockedDocument = Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if ($lockedDocument->partner_id === null) {
                throw new RuntimeException('La venta debe tener un cliente para utilizar saldo a favor.');
            }

            $ids = collect($rows)->pluck('payment_id')->map(fn (mixed $id): string => (string) $id)->all();
            $payments = Payment::query()
                ->where('company_id', $lockedDocument->company_id)
                ->whereIn('id', $ids)
                ->whereNull('document_id')
                ->where('direction', 'inbound')
                ->where('entry_type', 'receipt')
                ->with('reversal')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (Payment $payment): string => (string) $payment->id);
            if ($payments->count() !== count($ids)) {
                throw new RuntimeException('Uno o más anticipos no existen o no están disponibles.');
            }

            $receivables = $lockedDocument->receivables()->orderBy('installment_number')->lockForUpdate()->get();
            $remainingByReceivable = $receivables->mapWithKeys(
                fn (Receivable $receivable): array => [(string) $receivable->id => $this->money($receivable->balance)],
            );

            foreach ($rows as $row) {
                /** @var Payment $payment */
                $payment = $payments->get((string) $row['payment_id']);
                if ((string) $payment->partner_id !== (string) $lockedDocument->partner_id) {
                    throw new RuntimeException('El anticipo pertenece a otro cliente.');
                }
                if ((string) $payment->currency !== (string) $lockedDocument->currency) {
                    throw new RuntimeException('La moneda del anticipo no coincide con la venta.');
                }

                $remaining = $this->money($row['amount']);
                if (! $remaining->isPositive() || $remaining->isGreaterThan($this->availableAmount($payment))) {
                    throw new RuntimeException('El importe supera el saldo disponible del anticipo.');
                }

                if ($receivables->isEmpty()) {
                    PaymentAllocation::query()->create([
                        'company_id' => $lockedDocument->company_id,
                        'payment_id' => $payment->id,
                        'document_id' => $lockedDocument->id,
                        'amount' => (string) $remaining,
                        'entry_type' => 'application',
                    ]);

                    continue;
                }

                foreach ($receivables as $receivable) {
                    if (! $remaining->isPositive()) {
                        break;
                    }
                    /** @var BigDecimal $receivableBalance */
                    $receivableBalance = $remainingByReceivable->get((string) $receivable->id);
                    if (! $receivableBalance->isPositive()) {
                        continue;
                    }
                    $amount = $receivableBalance->isLessThan($remaining) ? $receivableBalance : $remaining;
                    PaymentAllocation::query()->create([
                        'company_id' => $lockedDocument->company_id,
                        'payment_id' => $payment->id,
                        'receivable_id' => $receivable->id,
                        'amount' => (string) $amount,
                        'entry_type' => 'application',
                    ]);
                    $remaining = $remaining->minus($amount);
                    $remainingByReceivable->put((string) $receivable->id, $receivableBalance->minus($amount));
                }
                if ($remaining->isPositive()) {
                    throw new RuntimeException('El anticipo supera el saldo financiado de la venta.');
                }
            }

            $receivables->each(fn (Receivable $receivable) => $this->receivableService->syncReceivable($receivable));

            return $payments->values()->map(fn (Payment $payment): Payment => $payment->fresh([
                'paymentMethod', 'partner', 'allocations.document', 'allocations.receivable.document', 'reversal',
            ]));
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
            if ($allocations->contains(fn (PaymentAllocation $allocation): bool => $allocation->document_id !== null)) {
                throw new RuntimeException('Este anticipo fue utilizado en una venta POS y no puede reversarse desde cartera.');
            }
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

        // Cash invoices do not create receivable installments. Their direct
        // receipts already settle the document, so the lack of allocations
        // must not make the same money reusable as an advance. Credit invoices
        // are allowed through while their initial allocation is being created.
        if ($payment->document_id !== null
            && ! Receivable::query()->where('document_id', $payment->document_id)->exists()) {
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
