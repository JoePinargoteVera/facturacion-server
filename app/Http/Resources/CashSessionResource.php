<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Cash\CashSessionStatus;
use App\Services\CashSessionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class CashSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $canViewExpected = $request->user()?->hasPermission('cash.view_expected') ?? false;
        $isClosed = $this->status === CashSessionStatus::Closed;
        $hasClosingCount = $isClosed || $this->status === CashSessionStatus::Closing;

        return [
            'id' => $this->id,
            'cash_register_id' => $this->cash_register_id,
            'user_id' => $this->user_id,
            'status' => $this->status->value,
            'opening_amount' => (string) $this->opening_amount,
            'opened_at' => $this->opened_at?->toISOString(),
            'opening_notes' => $this->opening_notes,
            'opener' => $this->whenLoaded('opener', fn (): ?array => $this->opener ? ['id' => $this->opener->id, 'name' => $this->opener->name] : null),
            'closing_started_at' => $this->closing_started_at?->toISOString(),
            'closing_requester' => $this->whenLoaded('closingRequester', fn (): ?array => $this->closingRequester ? ['id' => $this->closingRequester->id, 'name' => $this->closingRequester->name] : null),
            'closed_at' => $this->closed_at?->toISOString(),
            'closer' => $this->whenLoaded('closer', fn (): ?array => $this->closer ? ['id' => $this->closer->id, 'name' => $this->closer->name] : null),
            'expected_cash' => ($hasClosingCount || $canViewExpected)
                ? (string) ($this->expected_cash ?? app(CashSessionService::class)->expectedCash($this->resource))
                : null,
            'counted_cash' => $hasClosingCount ? (string) $this->counted_cash : null,
            'difference' => $hasClosingCount ? (string) $this->difference : null,
            'closing_notes' => $hasClosingCount ? $this->closing_notes : null,
            'count_breakdown' => $hasClosingCount ? ($this->count_breakdown ?? []) : [],
            'difference_reason' => $hasClosingCount ? $this->difference_reason : null,
            'approved_at' => $this->approved_at?->toISOString(),
            'approver' => $this->whenLoaded('approver', fn (): ?array => $this->approver ? ['id' => $this->approver->id, 'name' => $this->approver->name] : null),
            'register' => new CashRegisterResource($this->whenLoaded('register')),
            'cashier' => $this->whenLoaded('cashier', fn (): array => [
                'id' => $this->cashier->id,
                'name' => $this->cashier->name,
            ]),
            'movements' => CashMovementResource::collection($this->whenLoaded('movements')),
        ];
    }
}
