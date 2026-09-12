<?php

declare(strict_types=1);

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;

final class CloseCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    public function rules(): array
    {
        return [
            'counted_cash' => ['required', 'numeric', 'decimal:0,2', 'gte:0', 'max:999999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'difference_reason' => ['nullable', 'string', 'max:1000'],
            'count_breakdown' => ['nullable', 'array', 'max:30'],
            'count_breakdown.*.denomination' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:1000'],
            'count_breakdown.*.quantity' => ['required', 'integer', 'gte:0', 'max:100000'],
        ];
    }
}
