<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PurchaseResource extends JsonResource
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
            'supplier_id' => $this->supplier_id,
            'warehouse_id' => $this->warehouse_id,
            'number' => $this->number,
            'issue_date' => $this->issue_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'currency' => $this->currency,
            'status' => $this->status,
            'subtotal' => (float) $this->subtotal,
            'discount_total' => (float) $this->discount_total,
            'tax_total' => (float) $this->tax_total,
            'total' => (float) $this->total,
            'notes' => $this->notes,
            'received_at' => $this->received_at?->toISOString(),
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'cancellation_reason' => $this->cancellation_reason,
            'supplier' => $this->whenLoaded('supplier', fn () => [
                'id' => $this->supplier->id,
                'name' => $this->supplier->name,
                'identification' => $this->supplier->identification,
                'roles' => $this->supplier->roles->pluck('role')->values(),
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn () => $this->warehouse ? ['id' => $this->warehouse->id, 'name' => $this->warehouse->name] : null),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item) => [
                'id' => $item->id,
                'line_number' => $item->line_number,
                'product_id' => $item->product_id,
                'tax_id' => $item->tax_id,
                'warehouse_id' => $item->warehouse_id,
                'batch_code' => $item->batch_code,
                'expires_on' => $item->expires_on?->toDateString(),
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'returned_quantity' => (float) $item->returned_quantity,
                'unit_cost' => (float) $item->unit_cost,
                'discount' => (float) $item->discount,
                'tax_rate' => (float) $item->tax_rate,
                'subtotal' => (float) $item->subtotal,
                'tax_total' => (float) $item->tax_total,
                'total' => (float) $item->total,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'type' => $item->product->type,
                    'base_unit_id' => $item->product->base_unit_id,
                    'base_unit' => $item->product->baseUnit ? [
                        'id' => $item->product->baseUnit->id,
                        'code' => $item->product->baseUnit->code,
                        'name' => $item->product->baseUnit->name,
                        'symbol' => $item->product->baseUnit->symbol,
                        'decimal_precision' => (int) $item->product->baseUnit->decimal_precision,
                    ] : null,
                    'track_inventory' => (bool) $item->product->track_inventory,
                    'track_batches' => (bool) $item->product->track_batches,
                    'track_expiration' => (bool) $item->product->track_expiration,
                    'allow_fractional_quantity' => (bool) $item->product->allow_fractional_quantity,
                ] : null,
                'tax' => $item->tax ? ['id' => $item->tax->id, 'name' => $item->tax->name, 'percentage' => (float) $item->tax->percentage] : null,
            ])->values()),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'download_url' => route('purchases.attachments.download', [$this->id, $attachment->id]),
            ])->values()),
            'returns' => $this->whenLoaded('returns', fn () => $this->returns->map(fn ($return) => [
                'id' => $return->id, 'number' => $return->number,
                'return_date' => $return->return_date?->toDateString(), 'total' => (float) $return->total,
                'reason' => $return->reason,
            ])->values()),
            'payable' => $this->whenLoaded('payable', fn () => $this->payable ? (new PayableResource($this->payable))->resolve() : null),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
