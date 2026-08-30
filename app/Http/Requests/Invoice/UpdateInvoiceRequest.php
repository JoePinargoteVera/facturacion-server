<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoice;

use Illuminate\Validation\Rule;

final class UpdateInvoiceRequest extends InvoiceItemsRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge([
            'partner_id' => $this->normalizeNullableString($this->input('partner_id')),
        ]);
    }

    public function rules(): array
    {
        $companyId = (string) $this->input('company_id', '');

        return [
            ...$this->invoiceItemRules(),
            'partner_id' => [
                'required', 'uuid',
                Rule::exists('partners', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
            ],
            'issue_date' => ['nullable', 'date'],
            'payment_terms_days' => ['sometimes', 'integer', 'min:0', 'max:3650'],
            'due_date' => ['nullable', 'date'],
            'installments' => ['nullable', 'array', 'min:1', 'max:60'],
            'installments.*.due_date' => ['required', 'date'],
            'installments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'issue_now' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'partner_id.exists' => 'El cliente debe estar activo y pertenecer a la empresa del usuario.',
        ];
    }
}
