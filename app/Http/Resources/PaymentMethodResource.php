<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PaymentMethodResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'company_id' => $this->company_id,
            'name' => $this->name,
            'sri_code' => $this->sri_code,
            'active' => (bool) $this->active,
            'type' => $this->type,
            'affects_cash' => (bool) $this->affects_cash,
            'requires_reference' => (bool) $this->requires_reference,
        ];
    }
}
