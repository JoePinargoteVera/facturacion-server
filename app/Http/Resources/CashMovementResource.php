<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CashMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cash_session_id' => $this->cash_session_id,
            'type' => $this->type->value,
            'direction' => $this->direction,
            'amount' => (string) $this->amount,
            'document_id' => $this->document_id,
            'payment_id' => $this->payment_id,
            'reference' => $this->reference,
            'reason' => $this->reason,
            'occurred_at' => $this->occurred_at?->toISOString(),
            'created_by' => $this->created_by,
            'creator' => $this->whenLoaded('creator', fn (): ?array => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
        ];
    }
}
