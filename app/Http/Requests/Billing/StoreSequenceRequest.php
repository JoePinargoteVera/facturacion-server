<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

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
            'document_type' => ['required', Rule::in(config('allowed_values.sequence_document_types'))],
            'establishment' => ['required', 'regex:/^\d{3}$/'],
            'emission_point' => ['required', 'regex:/^\d{3}$/'],
            'current_number' => ['required', 'integer', 'min:0', 'max:999999998'],
            'admin_password' => ['required', 'string'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->user()?->company_id,
        ]);
    }
}
