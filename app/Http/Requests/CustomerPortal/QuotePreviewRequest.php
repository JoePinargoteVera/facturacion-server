<?php

declare(strict_types=1);

namespace App\Http\Requests\CustomerPortal;

use Illuminate\Foundation\Http\FormRequest;

final class QuotePreviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ];
    }
}
