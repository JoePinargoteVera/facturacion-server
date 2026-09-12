<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PosRefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'document_id' => $this->document_id,
            'cash_session_id' => $this->cash_session_id,
            'total' => (string) $this->total,
            'status' => $this->status,
            'fiscal_status' => $this->fiscal_status,
            'reference' => $this->reference,
            'reason' => $this->reason,
            'restock' => (bool) $this->restock,
            'processed_at' => $this->processed_at?->toISOString(),
            'payment_method' => $this->whenLoaded('paymentMethod', fn (): array => ['id' => $this->paymentMethod->id, 'name' => $this->paymentMethod->name, 'type' => $this->paymentMethod->type, 'affects_cash' => (bool) $this->paymentMethod->affects_cash]),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                'id' => $item->id,
                'document_item_id' => $item->document_item_id,
                'description' => $item->documentItem?->description,
                'quantity' => (string) $item->quantity,
                'total' => (string) $item->total,
            ])->values()->all()),
        ];
    }
}
