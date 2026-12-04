<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\CreditNoteSettlement;
use App\Models\Document;
use App\Models\PaymentMethod;
use App\Models\Receivable;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class CreditNoteSettlementService
{
    public function __construct(
        private ReceivableService $receivables,
        private InventoryCostingService $inventory,
        private CashSessionService $cash,
    ) {}

    public function available(Document $note): BigDecimal
    {
        return $this->money($note->total)->minus($this->money($note->creditSettlements()->sum('amount')));
    }

    public function applyAuthorized(Document $note): void
    {
        if ($note->type !== 'credit_note') {
            return;
        }
        DB::transaction(function () use ($note): void {
            $invoice = Document::query()->whereKey($note->original_document_id)->lockForUpdate()->firstOrFail();
            $locked = Document::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
            if ($locked->credit_applied_at !== null) {
                return;
            }
            $this->assertAuthorized($locked);
            $remaining = $this->money($locked->total);
            if ($locked->pos_refund_id) {
                $refund = $locked->linkedPosRefund()->lockForUpdate()->firstOrFail();
                if ($refund->status !== 'completed' || ! $remaining->isEqualTo((string) $refund->total)) {
                    throw new RuntimeException('La devolución POS no coincide con el crédito autorizado.');
                }
                CreditNoteSettlement::query()->create([
                    'company_id' => $locked->company_id, 'credit_note_id' => $locked->id, 'kind' => 'refund',
                    'amount' => (string) $remaining, 'pos_refund_id' => $refund->id,
                    'payment_method_id' => $refund->payment_method_id, 'cash_session_id' => $refund->cash_session_id,
                    'reference' => $refund->reference, 'processed_at' => now(), 'created_by' => $refund->processed_by,
                ]);
                $refund->forceFill(['fiscal_status' => 'credit_note_issued'])->save();
                $remaining = $this->money(0);
            }
            foreach ($invoice->receivables()->orderBy('installment_number')->lockForUpdate()->get() as $receivable) {
                if (! $remaining->isPositive()) {
                    break;
                }
                $amount = BigDecimal::min($remaining, $this->money($receivable->balance));
                if ($amount->isPositive()) {
                    $this->applyToReceivable($locked, $receivable, $amount, null);
                    $remaining = $remaining->minus($amount);
                }
            }
            if ($locked->credit_note_restock && ! $locked->pos_refund_id) {
                $invoice->load('items.product');
                foreach ($locked->items as $line) {
                    $original = $invoice->items->firstWhere('id', $line->original_document_item_id);
                    if ($original?->product?->tracksInventory()) {
                        $this->inventory->returnSaleItem($original, (string) $line->quantity, $invoice->warehouse_id);
                    }
                }
            }
            $invoice->forceFill(['credited_amount' => (string) $this->money($invoice->credited_amount)->plus($locked->total)])->save();
            $locked->forceFill(['credit_applied_at' => now()])->save();
        }, 3);
    }

    public function apply(Document $note, Receivable $receivable, mixed $value, User $actor): void
    {
        DB::transaction(function () use ($note, $receivable, $value, $actor): void {
            // Stable order also prevents cross-invoice applications from deadlocking.
            Document::query()->whereIn('id', [$note->original_document_id, $receivable->document_id])
                ->orderBy('id')->lockForUpdate()->get();
            $locked = Document::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
            $target = Receivable::query()->whereKey($receivable->id)->lockForUpdate()->firstOrFail();
            $this->assertAuthorized($locked);
            $targetDocument = $target->document;
            if ($targetDocument->status !== 'authorized' || $target->status === 'cancelled'
                || (string) $target->partner_id !== (string) $locked->partner_id
                || (string) $target->company_id !== (string) $locked->company_id
                || $targetDocument->currency !== $locked->currency) {
                throw new RuntimeException('La cuota debe ser de una factura autorizada del mismo cliente, empresa y moneda.');
            }
            $environment = $locked->sriEnvironmentCode();
            if ($environment === null || $targetDocument->sriEnvironmentCode() !== $environment) {
                throw new RuntimeException('La nota de crédito y la factura deben pertenecer al mismo ambiente del SRI.');
            }
            $amount = $this->money($value);
            if (! $amount->isPositive() || $amount->isGreaterThan($this->available($locked)) || $amount->isGreaterThan((string) $target->balance)) {
                throw new RuntimeException('El importe supera el crédito disponible o el saldo de la cuota.');
            }
            $this->applyToReceivable($locked, $target, $amount, $actor);
        }, 3);
    }

    public function refund(Document $note, array $data, User $actor): void
    {
        DB::transaction(function () use ($note, $data, $actor): void {
            Document::query()->whereKey($note->original_document_id)->lockForUpdate()->firstOrFail();
            $locked = Document::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
            $this->assertAuthorized($locked);
            $amount = $this->money($data['amount']);
            if (! $amount->isPositive() || $amount->isGreaterThan($this->available($locked))) {
                throw new RuntimeException('El reembolso supera el crédito disponible.');
            }
            $method = PaymentMethod::query()->where('active', true)->whereKey($data['payment_method_id'])->firstOrFail();
            if ($method->type === 'credit') {
                throw new RuntimeException('Selecciona un medio de devolución de dinero, como efectivo o transferencia.');
            }
            if ($method->requires_reference && trim((string) ($data['reference'] ?? '')) === '') {
                throw new RuntimeException('Este medio de pago requiere una referencia del reembolso.');
            }
            $movement = null;
            $session = null;
            if ($method->affects_cash) {
                $session = CashSession::query()->whereKey($data['cash_session_id'] ?? null)->first();
                if (! $session || ((string) $session->user_id !== (string) $actor->id && ! $actor->isAdmin())) {
                    throw new RuntimeException('Selecciona un turno abierto propio para devolver efectivo.');
                }
                $movement = $this->cash->recordCreditNoteRefund($session, $locked, (string) $amount, $actor, $data['reference'] ?? null);
            }
            CreditNoteSettlement::query()->create([
                'company_id' => $locked->company_id, 'credit_note_id' => $locked->id, 'kind' => 'refund',
                'amount' => (string) $amount, 'payment_method_id' => $method->id,
                'cash_session_id' => $session?->id, 'cash_movement_id' => $movement?->id,
                'reference' => $data['reference'] ?? null, 'processed_at' => now(), 'created_by' => $actor->id,
            ]);
        }, 3);
    }

    private function applyToReceivable(Document $note, Receivable $receivable, BigDecimal $amount, ?User $actor): void
    {
        CreditNoteSettlement::query()->create([
            'company_id' => $note->company_id, 'credit_note_id' => $note->id, 'receivable_id' => $receivable->id,
            'kind' => 'receivable', 'amount' => (string) $amount, 'processed_at' => now(), 'created_by' => $actor?->id,
        ]);
        $this->receivables->syncReceivable($receivable);
    }

    private function assertAuthorized(Document $note): void
    {
        if ($note->type !== 'credit_note' || $note->status !== 'authorized' || $note->sri_status !== 'authorized') {
            throw new RuntimeException('El crédito solo puede aplicarse o reembolsarse después de su autorización por el SRI.');
        }
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }
}
