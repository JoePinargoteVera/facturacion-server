<?php

declare(strict_types=1);

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'partner_id' => ['required', 'uuid', Rule::exists('partners', 'id')->where('company_id', $companyId)],
            'currency' => ['sometimes', 'string', Rule::in(['USD'])],
            'payment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'allow_unapplied' => ['sometimes', 'boolean'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', Rule::in(['cash', 'transfer', 'card', 'check', 'other'])],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'allocations' => ['sometimes', 'array', 'max:100'],
            'allocations.*.receivable_id' => [
                'required', 'uuid', 'distinct',
                Rule::exists('receivables', 'id')->where('company_id', $companyId),
            ],
            'allocations.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
        ];
    }
}
