<?php

namespace App\Http\Requests\Payment;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreOutgoingPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'partner_id' => ['required', 'uuid', Rule::exists('partners', 'id')->where('company_id', $companyId)],
            'currency' => ['sometimes', Rule::in(['USD'])],
            'payment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'allow_unapplied' => ['sometimes', 'boolean'],
            'payments' => ['required', 'array', 'min:1', 'max:10'],
            'payments.*.method' => ['required', Rule::in(['cash', 'transfer', 'card', 'check', 'other'])],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'allocations' => ['sometimes', 'array', 'max:100'],
            'allocations.*.payable_id' => ['required', 'uuid', 'distinct', Rule::exists('payables', 'id')->where('company_id', $companyId)],
            'allocations.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
        ];
    }

    public function messages(): array
    {
        return [
            'payments.*.method.in' => 'Selecciona un medio de pago válido: efectivo, transferencia, tarjeta, cheque u otro.',
            'payments.*.amount.decimal' => 'El importe del medio de pago admite máximo dos decimales.',
            'payments.*.amount.gt' => 'El importe del medio de pago debe ser mayor que cero.',
            'allocations.*.amount.decimal' => 'El importe aplicado admite máximo dos decimales.',
            'allocations.*.amount.gt' => 'El importe aplicado debe ser mayor que cero.',
        ];
    }
}
