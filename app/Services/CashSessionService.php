<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Cash\CashMovementType;
use App\Domain\Cash\CashSessionStatus;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\CreditNoteSettlement;
use App\Models\Document;
use App\Models\Payment;
use App\Models\PosRefund;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CashSessionService
{
    public function open(CashRegister $register, User $cashier, mixed $openingAmount, ?string $notes = null): CashSession
    {
        try {
            return DB::transaction(function () use ($register, $cashier, $openingAmount, $notes): CashSession {
                $lockedRegister = CashRegister::query()->whereKey($register->id)->lockForUpdate()->firstOrFail();
                if (! $lockedRegister->active) {
                    throw new RuntimeException('La caja seleccionada está inactiva.');
                }
                if ((string) $lockedRegister->company_id !== (string) $cashier->company_id) {
                    throw new RuntimeException('La caja no pertenece a la empresa del cajero.');
                }

                $amount = $this->money($openingAmount);
                if ($amount->isNegative()) {
                    throw new RuntimeException('El fondo inicial no puede ser negativo.');
                }

                $session = CashSession::query()->create([
                    'company_id' => $lockedRegister->company_id,
                    'cash_register_id' => $lockedRegister->id,
                    'user_id' => $cashier->id,
                    'status' => CashSessionStatus::Open,
                    'opening_amount' => (string) $amount,
                    'opened_at' => now(),
                    'opening_notes' => $notes,
                    'opened_by' => $cashier->id,
                ]);

                if ($amount->isPositive()) {
                    $this->createMovement(
                        $session,
                        CashMovementType::Opening,
                        (string) $amount,
                        $cashier,
                        'Fondo inicial',
                    );
                }

                return $this->load($session);
            }, 3);
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) {
                throw new RuntimeException('La caja o el cajero ya tiene un turno abierto.');
            }

            throw $exception;
        }
    }

    public function current(User $user, ?string $registerId = null): ?CashSession
    {
        return CashSession::query()
            ->where('company_id', $user->company_id)
            ->whereIn('status', [CashSessionStatus::Open->value, CashSessionStatus::Closing->value])
            ->when($registerId, fn ($query) => $query->where('cash_register_id', $registerId))
            ->where('user_id', $user->id)
            ->orderByDesc('opened_at')
            ->with(['register.warehouse', 'cashier:id,name,email'])
            ->first();
    }

    public function addManualMovement(
        CashSession $session,
        CashMovementType $type,
        mixed $amount,
        User $actor,
        string $reason,
        ?string $reference = null,
        ?string $idempotencyKey = null,
    ): CashMovement {
        if (! $type->isManual()) {
            throw new RuntimeException('El tipo de movimiento no puede registrarse manualmente.');
        }

        return DB::transaction(function () use ($session, $type, $amount, $actor, $reason, $reference, $idempotencyKey): CashMovement {
            $locked = $this->lockOperational($session, allowClosing: false);

            return $this->createMovement(
                $locked,
                $type,
                $amount,
                $actor,
                $reason,
                $reference,
                idempotencyKey: $idempotencyKey,
            );
        }, 3);
    }

    public function recordSalePayment(CashSession $session, Document $document, Payment $payment, User $actor): ?CashMovement
    {
        $payment->loadMissing('paymentMethod');
        if (! $payment->paymentMethod?->affects_cash) {
            return null;
        }

        $locked = $this->lockOperational($session, allowClosing: false);

        return $this->createMovement(
            $locked,
            CashMovementType::Sale,
            $payment->amount,
            $actor,
            'Cobro de venta POS',
            $payment->reference,
            $document,
            $payment,
        );
    }

    public function recordRefund(CashSession $session, Document $document, PosRefund $refund, User $actor): CashMovement
    {
        $locked = $this->lockOperational($session, allowClosing: false);

        return $this->createMovement(
            $locked,
            CashMovementType::Refund,
            $refund->total,
            $actor,
            'Reembolso de venta POS',
            $refund->reference,
            $document,
            posRefund: $refund,
        );
    }

    public function recordCustomerAdvance(CashSession $session, Document $document, Payment $payment, User $actor): ?CashMovement
    {
        $payment->loadMissing('paymentMethod');
        if (! $payment->paymentMethod?->affects_cash) {
            return null;
        }

        return $this->createMovement(
            $this->lockOperational($session, allowClosing: false),
            CashMovementType::CashIn,
            $payment->amount,
            $actor,
            'Saldo a favor generado en venta POS',
            $payment->reference,
            $document,
            $payment,
        );
    }

    public function recordCreditNoteRefund(CashSession $session, Document $note, string $amount, User $actor, ?string $reference): CashMovement
    {
        $locked = $this->lockOperational($session);
        if ($this->expectedCash($locked)->isLessThan($this->money($amount))) {
            throw new RuntimeException('La caja no tiene efectivo esperado suficiente para este reembolso.');
        }

        return $this->createMovement($locked, CashMovementType::Refund, $amount, $actor, 'Reembolso de nota de crédito '.$note->number, $reference, $note);
    }

    /** @param array<int, array{denomination: mixed, quantity: mixed}> $countBreakdown */
    public function close(
        CashSession $session,
        mixed $countedCash,
        User $actor,
        ?string $notes = null,
        array $countBreakdown = [],
        ?string $differenceReason = null,
    ): CashSession {
        return DB::transaction(function () use ($session, $countedCash, $actor, $notes, $countBreakdown, $differenceReason): CashSession {
            $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === CashSessionStatus::Closed) {
                throw new RuntimeException('El turno ya fue cerrado.');
            }
            if ($locked->status !== CashSessionStatus::Open) {
                throw new RuntimeException('Sólo un turno abierto puede cerrarse.');
            }

            $counted = $this->money($countedCash);
            if ($counted->isNegative()) {
                throw new RuntimeException('El efectivo contado no puede ser negativo.');
            }
            if ($countBreakdown !== []) {
                $breakdownTotal = collect($countBreakdown)->reduce(
                    fn (BigDecimal $total, array $row): BigDecimal => $total->plus(
                        $this->money($row['denomination'])->multipliedBy((int) $row['quantity']),
                    ),
                    BigDecimal::zero()->toScale(2),
                )->toScale(2, RoundingMode::HalfUp);
                if (! $breakdownTotal->isEqualTo($counted)) {
                    throw new RuntimeException('El conteo por denominación no coincide con el efectivo contado.');
                }
            }

            $locked->forceFill([
                'status' => CashSessionStatus::Closing,
                'closing_started_at' => now(),
                'closing_requested_by' => $actor->id,
            ])->save();

            $expected = $this->expectedCash($locked);
            $difference = $counted->minus($expected)->toScale(2, RoundingMode::HalfUp);
            $tolerance = $this->money(data_get($locked->register?->settings, 'difference_tolerance', '0'));
            $resolvedDifferenceReason = trim((string) ($differenceReason ?: $notes));
            if (! $difference->isZero() && $resolvedDifferenceReason === '') {
                throw new RuntimeException('Explica la diferencia encontrada en el arqueo.');
            }

            $locked->forceFill([
                'status' => $difference->abs()->isGreaterThan($tolerance) && ! $actor->hasPermission('cash.approve_difference')
                    ? CashSessionStatus::Closing
                    : CashSessionStatus::Closed,
                'expected_cash' => (string) $expected,
                'counted_cash' => (string) $counted,
                'difference' => (string) $difference,
                'count_breakdown' => $countBreakdown === [] ? null : $countBreakdown,
                'difference_reason' => $resolvedDifferenceReason !== '' ? $resolvedDifferenceReason : null,
                'closing_notes' => $notes,
                'closed_at' => $difference->abs()->isGreaterThan($tolerance) && ! $actor->hasPermission('cash.approve_difference') ? null : now(),
                'closed_by' => $difference->abs()->isGreaterThan($tolerance) && ! $actor->hasPermission('cash.approve_difference') ? null : $actor->id,
                'approved_by' => $difference->abs()->isGreaterThan($tolerance) && $actor->hasPermission('cash.approve_difference') ? $actor->id : null,
                'approved_at' => $difference->abs()->isGreaterThan($tolerance) && $actor->hasPermission('cash.approve_difference') ? now() : null,
            ])->save();

            return $this->load($locked);
        }, 3);
    }

    public function approveClose(CashSession $session, User $supervisor): CashSession
    {
        return DB::transaction(function () use ($session, $supervisor): CashSession {
            $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== CashSessionStatus::Closing || $locked->counted_cash === null) {
                throw new RuntimeException('El turno no tiene un arqueo pendiente de aprobación.');
            }

            $locked->forceFill([
                'status' => CashSessionStatus::Closed,
                'closed_at' => now(),
                'closed_by' => $supervisor->id,
                'approved_by' => $supervisor->id,
                'approved_at' => now(),
            ])->save();

            return $this->load($locked);
        }, 3);
    }

    public function expectedCash(CashSession $session): BigDecimal
    {
        $rows = CashMovement::query()
            ->where('cash_session_id', $session->id)
            ->get(['direction', 'amount']);

        return $rows->reduce(function (BigDecimal $total, CashMovement $movement): BigDecimal {
            $amount = $this->money($movement->amount);

            return $movement->direction === 'out' ? $total->minus($amount) : $total->plus($amount);
        }, BigDecimal::zero()->toScale(2))->toScale(2, RoundingMode::HalfUp);
    }

    /** @return array<string, mixed> */
    public function report(CashSession $session): array
    {
        $session = $this->load($session);
        $documents = Document::query()
            ->where('cash_session_id', $session->id)
            ->whereIn('status', ['issued', 'authorized'])
            ->get(['id', 'total']);
        $payments = Payment::query()
            ->where('cash_session_id', $session->id)
            ->with('paymentMethod:id,name,type,affects_cash')
            ->get();
        $refunds = PosRefund::query()
            ->where('cash_session_id', $session->id)
            ->where('status', 'completed')
            ->with('paymentMethod:id,name,type,affects_cash')
            ->get();
        $creditRefunds = CreditNoteSettlement::query()->where('cash_session_id', $session->id)
            ->where('kind', 'refund')->whereNull('pos_refund_id')->with('paymentMethod:id,name')->get();

        $sold = $documents->reduce(
            fn (BigDecimal $total, Document $document): BigDecimal => $total->plus($this->money($document->total)),
            BigDecimal::zero()->toScale(2),
        );
        $collected = $payments->reduce(function (BigDecimal $total, Payment $payment): BigDecimal {
            $amount = $this->money($payment->amount);

            return $payment->entry_type === 'reversal' ? $total->minus($amount) : $total->plus($amount);
        }, BigDecimal::zero()->toScale(2));
        $refunded = $refunds->reduce(
            fn (BigDecimal $total, PosRefund $refund): BigDecimal => $total->plus($this->money($refund->total)),
            BigDecimal::zero()->toScale(2),
        );
        $sold = $sold->minus($refunded);
        $collected = $collected->minus($refunded);
        foreach ($creditRefunds as $creditRefund) {
            $collected = $collected->minus((string) $creditRefund->amount);
            $sold = $sold->minus((string) $creditRefund->amount);
        }
        $byMethod = $payments->groupBy(fn (Payment $payment): string => $payment->paymentMethod?->name ?? $payment->method)
            ->map(fn ($rows): string => (string) $rows->reduce(function (BigDecimal $total, Payment $payment): BigDecimal {
                $amount = $this->money($payment->amount);

                return $payment->entry_type === 'reversal' ? $total->minus($amount) : $total->plus($amount);
            }, BigDecimal::zero()->toScale(2)))
            ->all();
        foreach ($refunds->groupBy(fn (PosRefund $refund): string => $refund->paymentMethod?->name ?? 'Reembolso') as $method => $rows) {
            $methodRefund = $rows->reduce(
                fn (BigDecimal $total, PosRefund $refund): BigDecimal => $total->plus($this->money($refund->total)),
                BigDecimal::zero()->toScale(2),
            );
            $byMethod[$method] = (string) $this->money($byMethod[$method] ?? 0)->minus($methodRefund);
        }
        foreach ($creditRefunds as $creditRefund) {
            $method = $creditRefund->paymentMethod?->name ?? 'Reembolso';
            $byMethod[$method] = (string) $this->money($byMethod[$method] ?? 0)->minus((string) $creditRefund->amount);
        }
        $credit = $sold->minus($collected);
        if ($credit->isNegative()) {
            $credit = BigDecimal::zero()->toScale(2);
        }

        return [
            'session' => $session,
            'sales_total' => (string) $sold,
            'collected_total' => (string) $collected,
            'credit_total' => (string) $credit,
            'payments_by_method' => $byMethod,
            'sales_count' => $documents->count(),
            'average_ticket' => $documents->isEmpty()
                ? '0.00'
                : (string) $sold->dividedBy($documents->count(), 2, RoundingMode::HalfUp),
            'expected_cash' => (string) $this->expectedCash($session),
            'movement_totals' => $session->movements->groupBy(fn (CashMovement $movement): string => $movement->type->value)
                ->map(fn ($rows): string => (string) $rows->reduce(
                    fn (BigDecimal $total, CashMovement $movement): BigDecimal => $total->plus($this->money($movement->amount)),
                    BigDecimal::zero()->toScale(2),
                ))
                ->all(),
        ];
    }

    /** @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function dashboard(User $user, array $filters): array
    {
        $sessions = CashSession::query()
            ->with(['register.warehouse', 'cashier:id,name', 'opener:id,name', 'closingRequester:id,name', 'closer:id,name', 'approver:id,name'])
            ->when($filters['cash_register_id'] ?? null, fn ($query, $value) => $query->where('cash_register_id', $value))
            ->when($filters['user_id'] ?? null, fn ($query, $value) => $query->where('user_id', $value))
            ->when($filters['status'] ?? null, fn ($query, $value) => $query->where('status', $value))
            ->when($filters['from'] ?? null, fn ($query, $value) => $query->whereDate('opened_at', '>=', $value))
            ->when($filters['to'] ?? null, fn ($query, $value) => $query->whereDate('opened_at', '<=', $value))
            ->latest('opened_at')
            ->limit(200)
            ->get();

        $rows = $sessions->map(function (CashSession $session): array {
            $report = $this->report($session);

            return [
                'session' => $report['session'],
                'sales_total' => $report['sales_total'],
                'collected_total' => $report['collected_total'],
                'credit_total' => $report['credit_total'],
                'sales_count' => $report['sales_count'],
                'average_ticket' => $report['average_ticket'],
                'expected_cash' => $report['expected_cash'],
                'payments_by_method' => $report['payments_by_method'],
            ];
        });

        return [
            'filters' => $filters,
            'cashiers' => User::query()->where('active', true)->orderBy('name')->get(['id', 'name'])->map(fn (User $cashier): array => [
                'id' => $cashier->id,
                'name' => $cashier->name,
            ])->values()->all(),
            'totals' => [
                'sessions' => $sessions->count(),
                'open_sessions' => $sessions->where('status', CashSessionStatus::Open)->count(),
                'pending_approval' => $sessions->where('status', CashSessionStatus::Closing)->count(),
                'sales' => $this->sumDashboardMoney($rows, 'sales_total'),
                'collected' => $this->sumDashboardMoney($rows, 'collected_total'),
                'credit' => $this->sumDashboardMoney($rows, 'credit_total'),
                'differences' => (string) $sessions->reduce(
                    fn (BigDecimal $total, CashSession $session): BigDecimal => $total->plus($this->money($session->difference ?? 0)),
                    BigDecimal::zero()->toScale(2),
                ),
            ],
            'rows' => $rows->values()->all(),
        ];
    }

    public function lockOperational(CashSession $session, bool $allowClosing = false): CashSession
    {
        $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
        $allowed = $allowClosing
            ? [CashSessionStatus::Open, CashSessionStatus::Closing]
            : [CashSessionStatus::Open];
        if (! in_array($locked->status, $allowed, true)) {
            throw new RuntimeException('El turno de caja no está abierto.');
        }

        return $locked;
    }

    private function createMovement(
        CashSession $session,
        CashMovementType $type,
        mixed $amount,
        User $actor,
        string $reason,
        ?string $reference = null,
        ?Document $document = null,
        ?Payment $payment = null,
        ?PosRefund $posRefund = null,
        ?string $idempotencyKey = null,
    ): CashMovement {
        $money = $this->money($amount);
        if (! $money->isPositive()) {
            throw new RuntimeException('El importe del movimiento debe ser mayor que cero.');
        }
        if (trim($reason) === '') {
            throw new RuntimeException('El movimiento de caja requiere un motivo.');
        }

        return CashMovement::query()->create([
            'company_id' => $session->company_id,
            'cash_session_id' => $session->id,
            'type' => $type,
            'direction' => $type->direction(),
            'amount' => (string) $money,
            'document_id' => $document?->id,
            'payment_id' => $payment?->id,
            'pos_refund_id' => $posRefund?->id,
            'reference' => $reference,
            'reason' => trim($reason),
            'occurred_at' => now(),
            'created_by' => $actor->id,
            'idempotency_key' => $idempotencyKey,
        ]);
    }

    private function load(CashSession $session): CashSession
    {
        return $session->fresh([
            'register.warehouse',
            'cashier:id,name,email',
            'opener:id,name',
            'closingRequester:id,name',
            'closer:id,name',
            'approver:id,name',
            'movements.creator:id,name',
        ]);
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }

    private function sumDashboardMoney(Collection $rows, string $field): string
    {
        return (string) $rows->reduce(
            fn (BigDecimal $total, array $row): BigDecimal => $total->plus($this->money($row[$field] ?? 0)),
            BigDecimal::zero()->toScale(2),
        );
    }
}
