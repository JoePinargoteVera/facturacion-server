<?php

namespace App\Http\Requests\Partner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $identificationType = $this->input('identification_type') ?: 'ci';

        if ($identificationType === 'cedula') {
            $identificationType = 'ci';
        }

        if ($identificationType === 'pasaporte') {
            $identificationType = 'passport';
        }

        $this->merge([
            'company_id' => $this->user()?->company_id,
            'identification_type' => $identificationType,
            'identification' => is_string($this->input('identification')) ? trim($this->input('identification')) : null,
            'roles' => $this->input('roles', $this->filled('type') ? [$this->input('type')] : ['customer']),
        ]);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'type' => ['sometimes', 'in:customer,supplier'],
            'roles' => ['required', 'array', 'min:1', 'max:2'],
            'roles.*' => ['required', 'distinct', 'in:customer,supplier'],
            'name' => ['required', 'string', 'max:255'],
            'identification_type' => ['required', 'in:ci,ruc,passport'],
            'identification' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'active' => ['nullable', 'boolean'],
        ];
    }
}
