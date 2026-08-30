<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExpenseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'expense_category_id' => $this->expense_category_id,
            'partner_id' => $this->partner_id,
            'cost_center_id' => $this->cost_center_id,
            'recurrence_id' => $this->recurrence_id,
            'reference_number' => $this->reference_number,
            'description' => $this->description,
            'expense_date' => $this->expense_date?->toDateString(),
            'due_date' => $this->due_date?->toDateString(),
            'currency' => $this->currency,
            'subtotal' => (float) $this->subtotal,
            'tax_total' => (float) $this->tax_total,
            'total' => (float) $this->total,
            'paid_amount' => (float) $this->paid_amount,
            'balance' => (float) $this->balance,
            'status' => $this->status,
            'notes' => $this->notes,
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'cancellation_reason' => $this->cancellation_reason,
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category?->id,
                'name' => $this->category?->name,
            ]),
            'partner' => $this->whenLoaded('partner', fn () => $this->partner ? [
                'id' => $this->partner->id,
                'name' => $this->partner->name,
                'identification' => $this->partner->identification,
            ] : null),
            'cost_center' => $this->whenLoaded('costCenter', fn () => $this->costCenter ? [
                'id' => $this->costCenter->id,
                'code' => $this->costCenter->code,
                'name' => $this->costCenter->name,
            ] : null),
            'payments' => $this->whenLoaded('payments', fn () => $this->payments->map(fn ($payment) => [
                'id' => $payment->id,
                'amount' => (float) $payment->amount,
                'paid_at' => $payment->paid_at?->toISOString(),
                'method' => $payment->method,
                'reference' => $payment->reference,
                'notes' => $payment->notes,
                'reversed_at' => $payment->reversed_at?->toISOString(),
                'reversal_reason' => $payment->reversal_reason,
            ])->values()),
            'attachments' => $this->whenLoaded('attachments', fn () => $this->attachments->map(fn ($attachment) => [
                'id' => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'size' => $attachment->size,
                'download_url' => route('expenses.attachments.download', [$this->id, $attachment->id]),
            ])->values()),
            'recurrence' => $this->whenLoaded('recurrence', fn () => $this->recurrence ? [
                'id' => $this->recurrence->id,
                'frequency' => $this->recurrence->frequency,
                'interval' => $this->recurrence->interval,
                'next_run_date' => $this->recurrence->next_run_date?->toDateString(),
                'active' => $this->recurrence->active,
            ] : null),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
