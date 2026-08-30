<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $applications = $this->relationLoaded('allocations')
            ? $this->allocations->where('entry_type', 'application')->sum('amount')
            : 0;
        $isOriginal = in_array($this->entry_type, ['receipt', 'disbursement'], true);
        $isReversed = $isOriginal
            && $this->relationLoaded('reversal')
            && $this->reversal !== null;

        return [
            'id' => $this->id,
            'batch_id' => $this->batch_id,
            'partner_id' => $this->partner_id,
            'direction' => $this->direction,
            'entry_type' => $this->entry_type,
            'status' => $isReversed ? 'reversed' : 'posted',
            'method' => $this->method,
            'amount' => (float) $this->amount,
            'allocated_amount' => (float) $applications,
            'unapplied_amount' => $isOriginal && ! $isReversed
                ? max(0, round((float) $this->amount - (float) $applications, 2))
                : 0,
            'currency' => $this->currency,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'payment_date' => $this->payment_date?->toISOString(),
            'reverses_payment_id' => $this->reverses_payment_id,
            'partner' => $this->whenLoaded('partner', fn (): array => [
                'id' => $this->partner->id,
                'name' => $this->partner->name,
                'identification' => $this->partner->identification,
            ]),
            'allocations' => $this->whenLoaded('allocations', fn () => $this->allocations->map(fn ($allocation): array => [
                'id' => $allocation->id,
                'receivable_id' => $allocation->receivable_id,
                'payable_id' => $allocation->payable_id,
                'amount' => (float) $allocation->amount,
                'entry_type' => $allocation->entry_type,
                'document_number' => $allocation->receivable?->document?->number,
                'source_number' => $allocation->payable?->purchase?->number
                    ?? $allocation->payable?->expense?->reference_number
                    ?? $allocation->payable?->expense?->description,
            ])->values()),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
