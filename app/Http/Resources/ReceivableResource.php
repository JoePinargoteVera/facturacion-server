<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ReceivableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_id' => $this->document_id,
            'partner_id' => $this->partner_id,
            'installment_number' => $this->installment_number,
            'due_date' => $this->due_date?->toDateString(),
            'amount' => (float) $this->amount,
            'paid_amount' => (float) $this->paid_amount,
            'credited_amount' => (float) $this->credited_amount,
            'balance' => (float) $this->balance,
            'status' => $this->status,
            'document' => $this->whenLoaded('document', fn (): array => [
                'id' => $this->document->id,
                'number' => $this->document->number,
                'issue_date' => $this->document->issue_date?->toDateString(),
                'currency' => $this->document->currency,
                'status' => $this->document->status,
            ]),
            'partner' => $this->whenLoaded('partner', fn (): array => [
                'id' => $this->partner->id,
                'name' => $this->partner->name,
                'identification' => $this->partner->identification,
            ]),
        ];
    }
}
