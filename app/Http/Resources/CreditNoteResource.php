<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\SerializedData;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CreditNoteResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $settlements = $this->creditSettlements;
        $applied = BigDecimal::zero()->toScale(2);
        $refunded = BigDecimal::zero()->toScale(2);
        foreach ($settlements as $row) {
            if ($row->kind === 'receivable') {
                $applied = $applied->plus((string) $row->amount);
            } else {
                $refunded = $refunded->plus((string) $row->amount);
            }
        }

        return [
            ...SerializedData::serializeDocument($this->resource),
            'original_document_id' => $this->original_document_id,
            'original_document' => $this->credit_note_reference,
            'pos_refund_id' => $this->pos_refund_id,
            'kind' => $this->credit_note_kind, 'reason' => $this->credit_note_reason,
            'restock' => (bool) $this->credit_note_restock,
            'credit_applied_at' => $this->credit_applied_at?->toIso8601String(),
            'applied_amount' => (string) $applied,
            'refunded_amount' => (string) $refunded,
            'available_credit' => $this->status === 'authorized'
                ? (string) BigDecimal::of((string) $this->total)->minus($applied)->minus($refunded) : '0.00',
            'can_discard' => $this->status === 'draft' || ($this->status === 'rejected'
                && $this->sriProcess?->state?->value === 'rejected' && $this->sriProcess->reception_accepted_at === null),
            'settlements' => $settlements->map(fn ($row) => [
                'id' => $row->id, 'kind' => $row->kind, 'amount' => (string) $row->amount,
                'receivable_id' => $row->receivable_id, 'pos_refund_id' => $row->pos_refund_id,
                'document_number' => $row->receivable?->document?->number,
                'installment_number' => $row->receivable?->installment_number,
                'reference' => $row->reference, 'payment_method' => $row->paymentMethod?->name,
                'processed_at' => $row->processed_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
