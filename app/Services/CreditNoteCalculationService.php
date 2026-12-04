<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\PosRefundItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

final readonly class CreditNoteCalculationService
{
    public function __construct(private InvoiceSnapshotService $snapshots) {}

    public function assertSource(Document $invoice, string $kind = 'return'): void
    {
        if ($invoice->type !== 'invoice' || $invoice->status !== 'authorized' || $invoice->sri_status !== 'authorized') {
            throw new RuntimeException('La nota de crédito requiere una factura autorizada por el SRI.');
        }
        $invoice->loadMissing('partner');
        if ($invoice->is_final_consumer || $invoice->partner_id === null
            || data_get($invoice->issued_snapshot, 'partner.identification', $invoice->partner?->identification) === '9999999999999') {
            throw new RuntimeException('Una factura de consumidor final transmitida al SRI no puede modificarse con nota de crédito.');
        }
        $invoice->loadMissing(['company', 'items']);
        $currentEnvironment = $invoice->company->environment === 'prod' ? '2' : '1';
        $accessKey = (string) $invoice->access_key;
        $issuedRuc = preg_match('/^[0-9]{49}$/D', $accessKey) === 1
            ? substr($accessKey, 10, 13)
            : data_get($invoice->issued_snapshot, 'company.ruc');
        if ($invoice->sriEnvironmentCode() !== $currentEnvironment || $issuedRuc !== $invoice->company->ruc) {
            throw new RuntimeException('El RUC y ambiente deben coincidir con los de la factura original.');
        }
        $today = now((string) config('credit_notes.timezone'))->startOfDay();
        if ($invoice->issue_date->gt($today)) {
            throw new RuntimeException('La factura original tiene una fecha de emisión futura.');
        }
        if ($kind === 'cancellation' && $today->gt($invoice->issue_date->copy()->addMonthsNoOverflow((int) config('credit_notes.cancellation_months', 12)))) {
            throw new RuntimeException('La factura supera el plazo de 12 meses para anularla mediante nota de crédito.');
        }
        if (! preg_match('/^\d{3}-\d{3}-\d{9}$/', (string) $invoice->number)) {
            throw new RuntimeException('La factura original debe tener un número fiscal completo.');
        }
        foreach ($invoice->items as $item) {
            if ($item->tax_rate === null || $item->tax_amount === null || $item->total === null) {
                throw new RuntimeException('La factura no tiene valores históricos completos de impuestos.');
            }
        }
    }

    /** Pending notes and unlinked POS refunds also reserve the original sale. */
    public function available(Document $invoice, ?string $excludeNote = null, ?string $excludeRefund = null): array
    {
        $historical = $this->snapshots->forXml($invoice);
        $allCredits = DocumentItem::query()->whereIn('original_document_item_id', $historical->items->pluck('id'))
            ->whereHas('document', fn (Builder $query) => $query->where('type', 'credit_note')->where('status', '!=', 'cancelled')
                ->when($excludeNote, fn (Builder $q) => $q->whereKeyNot($excludeNote)))
            ->with('document:id,company_id,credit_note_kind')->get()->groupBy('original_document_item_id');
        $allPendingRefunds = PosRefundItem::query()->whereIn('document_item_id', $historical->items->pluck('id'))
            ->whereHas('refund', function (Builder $query) use ($excludeRefund): void {
                $query->where('status', 'completed')
                    ->when($excludeRefund, fn (Builder $q) => $q->whereKeyNot($excludeRefund))
                    ->whereNotIn('id', Document::query()->where('type', 'credit_note')->where('status', '!=', 'cancelled')
                        ->whereNotNull('pos_refund_id')->select('pos_refund_id'));
            })->get()->groupBy('document_item_id');
        $result = [];
        foreach ($historical->items as $item) {
            $lines = $allCredits->get($item->id, collect());
            $quantity = BigDecimal::of((string) $item->quantity);
            $base = $this->money($item->subtotal);
            $tax = $this->money($item->tax_amount);
            foreach ($lines as $line) {
                if ($line->document->credit_note_kind !== 'discount') {
                    $quantity = $quantity->minus((string) $line->quantity);
                }
                $base = $base->minus((string) $line->subtotal);
                $tax = $tax->minus((string) $line->tax_amount);
            }
            $pendingRefunds = $allPendingRefunds->get($item->id, collect());
            foreach ($pendingRefunds as $refundLine) {
                $refundBase = BigDecimal::of((string) $item->total)->isZero() ? $this->money(0)
                    : $this->money($item->subtotal)->multipliedBy($refundLine->total)->dividedBy((string) $item->total, 2, RoundingMode::HalfUp);
                $quantity = $quantity->minus((string) $refundLine->quantity);
                $base = $base->minus($refundBase);
                $tax = $tax->minus($this->money($refundLine->total)->minus($refundBase));
            }
            $result[] = [
                'document_item_id' => $item->id, 'description' => $item->description,
                'quantity' => (string) $item->quantity, 'tax_rate' => (string) $item->tax_rate,
                'unit_price' => (string) $item->unit_price,
                'available_quantity' => (string) BigDecimal::max($quantity, '0')->toScale(6),
                'available_subtotal' => (string) BigDecimal::max($base, '0')->toScale(2),
                'available_tax' => (string) BigDecimal::max($tax, '0')->toScale(2),
            ];
        }

        return $result;
    }

    /** Calculate exclusively from the original fiscal snapshot, never the current tax catalog. */
    public function calculate(Document $invoice, array $payload, ?string $excludeNote = null): array
    {
        $kind = $payload['kind'];
        $this->assertSource($invoice, $kind);
        $refund = null;
        $rows = $payload['items'] ?? [];
        if (! empty($payload['pos_refund_id'])) {
            $refund = $invoice->posRefunds()->with('items')->whereKey($payload['pos_refund_id'])->first();
            if (! $refund || $refund->status !== 'completed' || $kind !== 'return') {
                throw new RuntimeException('La devolución POS no pertenece a esta factura o no está disponible.');
            }
            if (Document::query()->where('pos_refund_id', $refund->id)->where('status', '!=', 'cancelled')
                ->when($excludeNote, fn (Builder $q) => $q->whereKeyNot($excludeNote))->exists()) {
                throw new RuntimeException('Esta devolución POS ya tiene una nota de crédito.');
            }
            $rows = $refund->items->map(fn ($line) => [
                'document_item_id' => $line->document_item_id, 'quantity' => (string) $line->quantity,
                'refund_total' => (string) $line->total,
            ])->all();
        }
        $available = collect($this->available($invoice, $excludeNote, $refund?->id))->keyBy('document_item_id');
        $historical = $this->snapshots->forXml($invoice);
        if ($kind === 'cancellation') {
            if ($refund || $invoice->creditNotes()->where('status', '!=', 'cancelled')->when($excludeNote, fn ($q) => $q->whereKeyNot($excludeNote))->exists()
                || $invoice->posRefunds()->where('status', 'completed')->exists()) {
                throw new RuntimeException('La anulación total requiere una factura sin notas ni devoluciones previas.');
            }
            $rows = $historical->items->map(fn ($item) => ['document_item_id' => $item->id, 'quantity' => (string) $item->quantity])->all();
        }
        if ($rows === [] || count(array_unique(array_column($rows, 'document_item_id'))) !== count($rows)) {
            throw new RuntimeException('Selecciona líneas distintas de la factura original.');
        }
        if ($kind === 'discount' && ($payload['restock'] ?? false)) {
            throw new RuntimeException('Un descuento no devuelve productos al inventario.');
        }
        $totals = ['subtotal' => $this->money(0), 'tax_total' => $this->money(0), 'discount_total' => $this->money(0)];
        $lines = [];
        foreach ($rows as $row) {
            $original = $historical->items->firstWhere('id', $row['document_item_id']);
            $room = $available->get($row['document_item_id']);
            if (! $original || ! $room) {
                throw new RuntimeException('Una línea no pertenece a la factura original.');
            }
            $baseAvailable = $this->money($room['available_subtotal']);
            $taxAvailable = $this->money($room['available_tax']);
            $quantityAvailable = BigDecimal::of($room['available_quantity']);
            $quantity = BigDecimal::of((string) ($kind === 'discount' ? $original->quantity : ($row['quantity'] ?? 0)))->toScale(6, RoundingMode::HalfUp);
            if (! $quantity->isPositive() || ($kind !== 'discount' && $quantity->isGreaterThan($quantityAvailable))) {
                throw new RuntimeException("La cantidad de {$original->description} supera el saldo disponible.");
            }
            if ($kind === 'discount') {
                $base = $this->money($row['base_amount'] ?? 0);
            } else {
                $base = $quantity->isEqualTo($quantityAvailable) ? $baseAvailable
                    : $baseAvailable->multipliedBy($quantity)->dividedBy($quantityAvailable, 2, RoundingMode::HalfUp);
            }
            $tax = $baseAvailable->isPositive() ? $taxAvailable->multipliedBy($base)->dividedBy($baseAvailable, 2, RoundingMode::HalfUp) : $this->money(0);
            if (isset($row['refund_total'])) {
                $refundTotal = $this->money($row['refund_total']);
                $totalAvailable = $baseAvailable->plus($taxAvailable);
                $base = $totalAvailable->isPositive() ? $baseAvailable->multipliedBy($refundTotal)->dividedBy($totalAvailable, 2, RoundingMode::HalfUp) : $this->money(0);
                $tax = $refundTotal->minus($base);
            }
            if ($base->isNegative() || $base->isGreaterThan($baseAvailable) || $tax->isNegative() || $tax->isGreaterThan($taxAvailable)) {
                throw new RuntimeException('El importe supera el saldo fiscal de la línea original.');
            }
            // Free lines are allowed in a full return; the document as a whole must be positive.
            $discount = $kind === 'discount' ? $this->money(0)
                : $this->money($original->discount)->multipliedBy($quantity)->dividedBy((string) $original->quantity, 2, RoundingMode::HalfUp);
            $unitPrice = $base->plus($discount)->dividedBy($quantity, 6, RoundingMode::HalfUp);
            $lines[] = [
                'original_document_item_id' => $original->id, 'product_id' => $original->product_id, 'tax_id' => $original->tax_id,
                'description' => $original->description, 'quantity' => (string) $quantity,
                'source_unit_price' => (string) $unitPrice, 'unit_price' => (string) $unitPrice,
                'source_discount' => (string) $discount, 'discount' => (string) $discount, 'tax_included' => false,
                'subtotal' => (string) $base, 'tax_rate' => (string) $original->tax_rate, 'tax_amount' => (string) $tax,
                'total' => (string) $base->plus($tax),
                'unit_cost_snapshot' => (string) ($original->unit_cost_snapshot ?? '0'),
                'cost_total_snapshot' => (string) (($refund ? $refund->restock : ($payload['restock'] ?? false))
                    ? BigDecimal::of((string) ($original->unit_cost_snapshot ?? 0))->multipliedBy($quantity)->toScale(2, RoundingMode::HalfUp) : $this->money(0)),
            ];
            $totals['subtotal'] = $totals['subtotal']->plus($base);
            $totals['tax_total'] = $totals['tax_total']->plus($tax);
            $totals['discount_total'] = $totals['discount_total']->plus($discount);
        }
        $total = $totals['subtotal']->plus($totals['tax_total']);
        if (! $total->isPositive() || ($refund && ! $total->isEqualTo((string) $refund->total))) {
            throw new RuntimeException('La nota debe tener un importe positivo y coincidir con la devolución vinculada.');
        }

        return [...array_map(strval(...), $totals), 'total' => (string) $total, 'items' => $lines];
    }

    private function money(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }
}
