<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

class StoreDigitalCertificateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'certificate_base64' => ['required', 'string', 'max:4194304'],
            'password' => ['required', 'string', 'min:1'],
            'key_password' => ['nullable', 'string'],
            'alias' => ['nullable', 'string', 'max:255'],
            'keystore_type' => ['nullable', 'string', 'max:50'],
            'full_chain' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'expires_at' => ['nullable', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->user()?->company_id,
        ]);
    }
}
