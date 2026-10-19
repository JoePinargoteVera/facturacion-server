<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PaymentTermResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'company_id' => (string) $this->company_id,
            'name' => (string) $this->name,
            'days' => (int) $this->days,
            'active' => (bool) $this->active,
        ];
    }
}
