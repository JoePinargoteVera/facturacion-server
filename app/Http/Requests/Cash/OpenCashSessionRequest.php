<?php

declare(strict_types=1);

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class OpenCashSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    public function rules(): array
    {
        return [
            'cash_register_id' => ['required', 'uuid', Rule::exists('cash_registers', 'id')->where('company_id', $this->user()?->company_id)],
            'opening_amount' => ['required', 'numeric', 'decimal:0,2', 'gte:0', 'max:999999999999.99'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
