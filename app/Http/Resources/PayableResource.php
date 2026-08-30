<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PayableResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'purchase_id' => $this->purchase_id,
            'expense_id' => $this->expense_id,
            'partner_id' => $this->partner_id,
            'source' => $this->purchase_id ? 'purchase' : 'expense',
            'source_number' => $this->purchase?->number ?? $this->expense?->reference_number ?? $this->expense?->description,
            'installment_number' => $this->installment_number,
            'due_date' => $this->due_date?->toDateString(),
            'currency' => $this->currency,
            'amount' => (float) $this->amount,
            'paid_amount' => (float) $this->paid_amount,
            'credit_amount' => (float) $this->credit_amount,
            'balance' => (float) $this->balance,
            'status' => $this->status,
            'partner' => $this->whenLoaded('partner', fn () => [
                'id' => $this->partner->id, 'name' => $this->partner->name,
                'identification' => $this->partner->identification,
            ]),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
