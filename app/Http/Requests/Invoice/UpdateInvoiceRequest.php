<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoice;

use Illuminate\Validation\Rule;

final class UpdateInvoiceRequest extends InvoiceItemsRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $normalized = [
            'partner_id' => $this->normalizeNullableString($this->input('partner_id')),
            'is_final_consumer' => $this->boolean('is_final_consumer'),
        ];

        if ($this->exists('payment_term_id')) {
            $normalized['payment_term_id'] = $this->normalizeNullableString($this->input('payment_term_id'));
        }

        $this->merge($normalized);
    }

    public function rules(): array
    {
        $companyId = (string) $this->input('company_id', '');

        return [
            ...$this->invoiceItemRules(),
            'is_final_consumer' => ['required', 'boolean'],
            'payment_method_id' => [
                'nullable', 'uuid',
                Rule::exists('payment_methods', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
            ],
            'partner_id' => [
                Rule::requiredIf(fn (): bool => ! $this->boolean('is_final_consumer')),
                Rule::prohibitedIf(fn (): bool => $this->boolean('is_final_consumer')),
                'nullable', 'uuid',
                Rule::exists('partners', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
            ],
            'issue_date' => ['nullable', 'date'],
            'sale_condition' => ['sometimes', Rule::in(['cash', 'credit'])],
            'payment_term_id' => [
                Rule::requiredIf(fn (): bool => $this->input('sale_condition') === 'credit'),
                Rule::prohibitedIf(fn (): bool => $this->input('sale_condition') === 'cash'),
                'nullable', 'uuid',
                Rule::exists('payment_terms', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
            ],
            'payment_terms_days' => ['prohibited'],
            'due_date' => ['prohibited'],
            'installments' => [
                Rule::prohibitedIf(fn (): bool => $this->input('sale_condition') === 'cash'),
                'nullable', 'array', 'min:1', 'max:60',
            ],
            'installments.*.due_date' => ['required', 'date', 'after_or_equal:issue_date'],
            'installments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'issue_now' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'partner_id.required' => 'Selecciona un cliente o activa consumidor final.',
            'partner_id.prohibited' => 'Consumidor final no puede conservar un cliente identificado.',
            'partner_id.exists' => 'El cliente debe estar activo y pertenecer a la empresa del usuario.',
            'payment_method_id.exists' => 'La forma de pago debe estar activa y pertenecer a la empresa del usuario.',
            'payment_term_id.required' => 'Selecciona un plazo de pago para la venta a credito.',
            'payment_term_id.exists' => 'El plazo debe estar activo y pertenecer a la empresa del usuario.',
        ];
    }
}
