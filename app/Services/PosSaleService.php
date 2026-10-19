<?php

declare(strict_types=1);

namespace App\Services;

use App\Actions\CreateInvoiceAction;
use App\Actions\IssueInvoiceAction;
use App\Actions\UpdateInvoiceAction;
use App\Domain\Billing\CreditSalesPolicy;
use App\Models\CashSession;
use App\Models\Document;
use App\Models\Payment;
use App\Models\PosSuspendedSale;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class PosSaleService
{
    public function __construct(
        private CreateInvoiceAction $createInvoice,
        private UpdateInvoiceAction $updateInvoice,
        private IssueInvoiceAction $issueInvoice,
        private PaymentLedgerService $payments,
        private CashSessionService $cash,
        private PromotionService $promotions,
    ) {}

    /** @param array<string, mixed> $payload
     * @return array{document: Document, payments: Collection<int, Payment>, applied_credits: array<int, array<string, mixed>>}
     */
    public function sell(array $payload, User $actor, string $operationKey): array
    {
        return DB::transaction(function () use ($payload, $actor, $operationKey): array {
            $session = CashSession::query()->whereKey($payload['cash_session_id'])->lockForUpdate()->firstOrFail();
            $this->assertCanOperate($session, $actor);
            $session = $this->cash->lockOperational($session);
            $session->loadMissing('register');

            $suspendedSale = null;
            if (! empty($payload['suspended_sale_id'])) {
                $suspendedSale = PosSuspendedSale::query()->whereKey($payload['suspended_sale_id'])->lockForUpdate()->firstOrFail();
                if ((string) $suspendedSale->cash_register_id !== (string) $session->cash_register_id) {
                    throw new RuntimeException('La venta suspendida pertenece a otra caja.');
                }
            }

            $credit = $this->money($payload['credit_amount'] ?? '0');
            $advanceRows = array_values($payload['advance_allocations'] ?? []);
            $advanceTotal = collect($advanceRows)->reduce(
                fn (BigDecimal $total, array $row): BigDecimal => $total->plus($this->money($row['amount'] ?? 0)),
                BigDecimal::zero()->toScale(2),
            );
            if ($credit->isNegative()) {
                throw new RuntimeException('El importe a crédito no puede ser negativo.');
            }
            if ($credit->isPositive() && ((bool) ($payload['is_final_consumer'] ?? false) || empty($payload['partner_id']))) {
                throw new RuntimeException('Una venta a crédito requiere un cliente identificado.');
            }

            $tenders = array_values($payload['payments'] ?? []);
            $invoiceData = [
                ...$payload,
                'company_id' => (string) $actor->company_id,
                'sale_condition' => $credit->isPositive() ? CreditSalesPolicy::CREDIT : CreditSalesPolicy::CASH,
                'payment_method_id' => $tenders[0]['payment_method_id'] ?? null,
                'issue_date' => now()->toDateString(),
                'currency' => 'USD',
            ];
            $invoiceData['items'] = $this->promotions->apply(
                (string) $actor->company_id,
                $payload['items'],
                $payload['partner_id'] ?? null,
            )['items'];

            $document = $this->draftForSale($invoiceData, $session);
            $total = $this->money($document->total);
            if ($credit->isGreaterThan($total)) {
                throw new RuntimeException('El importe a crédito no puede superar el total de la venta.');
            }

            if ($credit->plus($advanceTotal)->isGreaterThan($total)) {
                throw new RuntimeException('El crédito y los anticipos superan el total de la venta.');
            }

            $expectedTender = $total->minus($credit)->minus($advanceTotal)->toScale(2, RoundingMode::HalfUp);
            if ($expectedTender->isPositive() && $tenders === []) {
                throw new RuntimeException('Selecciona al menos un medio de pago.');
            }
            if ($expectedTender->isZero() && $tenders !== []) {
                throw new RuntimeException('Una venta totalmente a crédito no debe contener cobros inmediatos.');
            }

            $document->forceFill([
                'cash_register_id' => $session->cash_register_id,
                'cash_session_id' => $session->id,
                'warehouse_id' => $session->register?->warehouse_id,
                'is_pos' => true,
                'pos_status' => 'active',
                'pos_reference' => $document->pos_reference ?: $operationKey,
                'parked_at' => null,
            ])->save();

            $document = $this->issueInvoice->execute($document);
            $this->payments->applyCreditsToDocument($document, $advanceRows);
            $collected = new Collection;
            if ($expectedTender->isPositive()) {
                $collected = $this->payments->collectForDocument(
                    $document,
                    $tenders,
                    (string) $expectedTender,
                    (string) $session->id,
                    (string) $actor->id,
                    (bool) ($payload['keep_excess_as_advance'] ?? false),
                );
                $collected->each(fn (Payment $payment) => $payment->document_id === null
                    ? $this->cash->recordCustomerAdvance($session, $document, $payment, $actor)
                    : $this->cash->recordSalePayment($session, $document, $payment, $actor));
            }

            $document->forceFill(['pos_status' => 'completed'])->save();
            $suspendedSale?->delete();

            return [
                'document' => $document->fresh([
                    'company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product',
                    'issuedBy:id,name,email', 'payments.paymentMethod', 'receivables', 'sriProcess', 'cashRegister', 'cashSession',
                ]),
                'payments' => $collected,
                'applied_credits' => collect($advanceRows)->map(fn (array $row): array => [
                    'payment_id' => (string) $row['payment_id'],
                    'amount' => (float) $row['amount'],
                ])->values()->all(),
            ];
        }, 3);
    }

    /** @param array<string, mixed> $payload */
    public function suspend(array $payload, User $actor, string $operationKey): PosSuspendedSale
    {
        return DB::transaction(function () use ($payload, $actor): PosSuspendedSale {
            $session = CashSession::query()->whereKey($payload['cash_session_id'])->lockForUpdate()->firstOrFail();
            $this->assertCanOperate($session, $actor);
            $session = $this->cash->lockOperational($session);
            $session->loadMissing('register');

            return PosSuspendedSale::query()->create([
                'company_id' => (string) $actor->company_id,
                'cash_register_id' => $session->cash_register_id,
                'cash_session_id' => $session->id,
                'user_id' => $actor->id,
                'partner_id' => $payload['partner_id'] ?? null,
                'is_final_consumer' => (bool) ($payload['is_final_consumer'] ?? true),
                'items' => $payload['items'],
                'total' => $payload['total'],
                'note' => $payload['note'] ?? null,
                'parked_at' => now(),
            ])->load('partner');
        }, 3);
    }

    /** @param array<string, mixed> $invoiceData */
    private function draftForSale(array $invoiceData, CashSession $session): Document
    {
        $suspendedId = trim((string) ($invoiceData['suspended_document_id'] ?? ''));
        if ($suspendedId === '') {
            return $this->createInvoice->execute($invoiceData);
        }

        $document = Document::query()->whereKey($suspendedId)->lockForUpdate()->firstOrFail();
        if (! $document->is_pos || ! in_array($document->pos_status, ['suspended', 'active'], true) || $document->status !== 'draft') {
            throw new RuntimeException('La venta suspendida ya no puede cobrarse.');
        }
        if ((string) $document->cash_register_id !== (string) $session->cash_register_id) {
            throw new RuntimeException('La venta suspendida pertenece a otra caja.');
        }

        return $this->updateInvoice->execute($document, $invoiceData);
    }

    private function assertCanOperate(CashSession $session, User $actor): void
    {
        if ((string) $session->company_id !== (string) $actor->company_id) {
            throw new RuntimeException('El turno no pertenece a la empresa del usuario.');
        }
        if ((string) $session->user_id !== (string) $actor->id && ! $actor->isAdmin()) {
            throw new RuntimeException('El turno pertenece a otro cajero.');
        }
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
