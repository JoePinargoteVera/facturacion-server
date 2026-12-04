<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\PaymentMethod;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class PosRefundService
{
    public function __construct(
        private InventoryCostingService $inventory,
        private CashSessionService $cash,
    ) {}

    /** @param array<string, mixed> $payload */
    public function refund(Document $document, array $payload, User $actor, string $idempotencyKey): PosRefund
    {
        return DB::transaction(function () use ($document, $payload, $actor, $idempotencyKey): PosRefund {
            $sale = Document::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            if (! $sale->is_pos || $sale->pos_status !== 'completed' || ! in_array($sale->status, ['issued', 'authorized'], true)) {
                throw new RuntimeException('Sólo se puede devolver una venta POS emitida y completada.');
            }
            if ((string) $sale->company_id !== (string) $actor->company_id) {
                throw new RuntimeException('La venta no pertenece a la empresa del usuario.');
            }
            if (BigDecimal::of((string) $sale->balance)->isPositive()) {
                throw new RuntimeException('Una venta con cartera pendiente requiere primero un ajuste de crédito.');
            }

            $session = CashSession::query()->whereKey($payload['cash_session_id'])->lockForUpdate()->firstOrFail();
            if ((string) $session->cash_register_id !== (string) $sale->cash_register_id) {
                throw new RuntimeException('La devolución debe procesarse en la misma caja de la venta.');
            }
            if ((string) $session->user_id !== (string) $actor->id && ! $actor->isAdmin()) {
                throw new RuntimeException('El turno pertenece a otro cajero.');
            }
            $session = $this->cash->lockOperational($session);

            $method = PaymentMethod::query()->whereKey($payload['payment_method_id'])->lockForUpdate()->firstOrFail();
            if ($method->requires_reference && trim((string) ($payload['reference'] ?? '')) === '') {
                throw new RuntimeException("El medio {$method->name} requiere referencia.");
            }

            $sale->load('items.product');
            $requested = collect($payload['items'])->keyBy('document_item_id');
            $total = BigDecimal::zero()->toScale(2);
            $resolvedItems = [];
            foreach ($requested as $itemId => $row) {
                /** @var DocumentItem|null $item */
                $item = $sale->items->firstWhere('id', $itemId);
                if (! $item) {
                    throw new RuntimeException('Una línea seleccionada no pertenece a la venta.');
                }
                if (DocumentItem::query()->where('original_document_item_id', $item->id)
                    ->whereHas('document', fn ($q) => $q->where('type', 'credit_note')->where('status', '!=', 'cancelled')->whereNull('pos_refund_id'))->exists()) {
                    throw new RuntimeException('Esta línea ya tiene una nota de crédito. Procesa su saldo desde Notas de crédito para evitar un reembolso duplicado.');
                }

                $quantity = BigDecimal::of((string) $row['quantity'])->toScale(6, RoundingMode::HalfUp);
                $alreadyReturned = BigDecimal::of((string) PosRefundItem::query()->where('document_item_id', $item->id)->sum('quantity'))->toScale(6, RoundingMode::HalfUp);
                $remaining = BigDecimal::of((string) $item->quantity)->minus($alreadyReturned);
                if (! $quantity->isPositive() || $quantity->isGreaterThan($remaining)) {
                    throw new RuntimeException("La cantidad devuelta de {$item->description} supera {$remaining} disponible.");
                }

                $previousTotal = BigDecimal::of((string) PosRefundItem::query()->where('document_item_id', $item->id)->sum('total'))->toScale(2, RoundingMode::HalfUp);
                $lineTotal = $quantity->isEqualTo($remaining)
                    ? BigDecimal::of((string) $item->total)->minus($previousTotal)->toScale(2, RoundingMode::HalfUp)
                    : BigDecimal::of((string) $item->total)->multipliedBy($quantity)->dividedBy((string) $item->quantity, 2, RoundingMode::HalfUp);
                if (! $lineTotal->isPositive()) {
                    throw new RuntimeException("La línea {$item->description} no genera un reembolso positivo.");
                }

                $total = $total->plus($lineTotal);
                $resolvedItems[] = compact('item', 'quantity', 'lineTotal');
            }

            $refunded = BigDecimal::of((string) PosRefund::query()->where('document_id', $sale->id)->where('status', 'completed')->sum('total'))->toScale(2, RoundingMode::HalfUp);
            if ($refunded->plus($total)->isGreaterThan(BigDecimal::of((string) $sale->paid_amount))) {
                throw new RuntimeException('El reembolso acumulado supera el importe cobrado de la venta.');
            }
            if ($method->affects_cash && $this->cash->expectedCash($session)->isLessThan($total)) {
                throw new RuntimeException('La caja no tiene efectivo esperado suficiente para este reembolso.');
            }

            $refund = PosRefund::query()->create([
                'company_id' => $sale->company_id,
                'document_id' => $sale->id,
                'cash_session_id' => $session->id,
                'payment_method_id' => $method->id,
                'total' => (string) $total,
                'status' => 'completed',
                'fiscal_status' => $sale->is_final_consumer ? 'not_permitted' : 'credit_note_required',
                'reference' => $payload['reference'] ?? null,
                'reason' => trim((string) $payload['reason']),
                'restock' => (bool) $payload['restock'],
                'processed_by' => $actor->id,
                'processed_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);

            foreach ($resolvedItems as $resolved) {
                PosRefundItem::query()->create([
                    'company_id' => $sale->company_id,
                    'pos_refund_id' => $refund->id,
                    'document_item_id' => $resolved['item']->id,
                    'quantity' => (string) $resolved['quantity'],
                    'total' => (string) $resolved['lineTotal'],
                ]);
                if ((bool) $payload['restock'] && $resolved['item']->product?->tracksInventory()) {
                    $this->inventory->returnSaleItem($resolved['item'], $resolved['quantity'], $sale->warehouse_id);
                }
            }

            if ($method->affects_cash) {
                $this->cash->recordRefund($session, $sale, $refund, $actor);
            }

            return $refund->fresh(['document.partner', 'items.documentItem.product', 'paymentMethod', 'session.register', 'processor:id,name']);
        }, 3);
    }
}
