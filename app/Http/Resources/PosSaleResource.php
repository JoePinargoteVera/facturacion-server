<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\support\SerializedData;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PosSaleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'document' => SerializedData::serializeDocument($this->resource['document']),
            'payments' => PaymentResource::collection($this->resource['payments'])->resolve($request),
            'applied_credits' => $this->resource['applied_credits'] ?? [],
        ];
    }
}
