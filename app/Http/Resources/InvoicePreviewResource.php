<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Domain\Billing\Calculation\InvoiceCalculationResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin InvoiceCalculationResult */
final class InvoicePreviewResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return $this->resource->toArray();
    }
}
