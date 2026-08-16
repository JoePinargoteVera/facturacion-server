<?php

namespace App\Http\Requests\Partner;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePartnerRequest extends FormRequest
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
            'identification_type' => $identificationType,
        ]);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'required', 'uuid', 'exists:companies,id'],
            'type' => ['sometimes', 'required', 'in:customer,supplier'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'identification_type' => ['sometimes', 'nullable', 'in:ci,ruc,passport'],
            'identification' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
