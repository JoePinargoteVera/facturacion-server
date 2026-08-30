<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class StoreSequenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'document_type' => ['required', 'in:invoice,credit_note,debit_note,retention,remission'],
            'establishment' => ['required', 'regex:/^\d{3}$/'],
            'emission_point' => ['required', 'regex:/^\d{3}$/'],
            'current_number' => ['nullable', 'integer', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->user()?->company_id,
        ]);
    }
}
