<?php

namespace App\Http\Requests\Partner;

use Illuminate\Foundation\Http\FormRequest;

class StorePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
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
            'company_id' => $this->input('company_id') ?? $this->user()?->company_id,
            'identification_type' => $identificationType,
        ]);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'type' => ['required', 'in:customer,supplier'],
            'name' => ['required', 'string', 'max:255'],
            'identification_type' => ['nullable', 'in:ci,ruc,passport'],
            'identification' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
