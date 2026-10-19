<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'type' => ['sometimes', Rule::in(config('allowed_values.partner_types'))],
            'roles' => ['required', 'array', 'min:1', 'max:'.count(config('allowed_values.partner_types'))],
            'roles.*' => ['required', 'distinct', Rule::in(config('allowed_values.partner_types'))],
            'name' => ['required', 'string', 'max:255'],
            'identification_type' => ['nullable', Rule::in(config('allowed_values.identification_types'))],
            'identification' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $identificationType = $this->input('identification_type');

        if ($identificationType === 'cedula') {
            $identificationType = 'ci';
        }

        if ($identificationType === 'pasaporte') {
            $identificationType = 'passport';
        }

        $this->merge([
            'identification_type' => $identificationType,
            'company_id' => $this->user()?->company_id,
            'roles' => $this->input('roles', $this->filled('type') ? [$this->input('type')] : ['customer']),
        ]);
    }
}
