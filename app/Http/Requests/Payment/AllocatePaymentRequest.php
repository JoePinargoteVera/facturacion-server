<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AllocatePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'allocations' => ['required', 'array', 'min:1', 'max:100'],
            'allocations.*.receivable_id' => [
                'required', 'uuid', 'distinct',
                Rule::exists('receivables', 'id')->where('company_id', $companyId),
            ],
            'allocations.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
        ];
    }
}
