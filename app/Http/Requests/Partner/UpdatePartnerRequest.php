<?php

namespace App\Http\Requests\Partner;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdatePartnerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $identificationType = $this->has('identification_type') ? ($this->input('identification_type') ?: 'ci') : null;

        if ($identificationType === 'cedula') {
            $identificationType = 'ci';
        }

        if ($identificationType === 'pasaporte') {
            $identificationType = 'passport';
        }

        $prepared = [
            'identification' => is_string($this->input('identification')) ? trim($this->input('identification')) : $this->input('identification'),
        ];
        if ($identificationType !== null) $prepared['identification_type'] = $identificationType;
        if (! $this->has('roles') && $this->filled('type')) {
            $prepared['roles'] = [$this->input('type')];
        }
        $this->merge($prepared);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'type' => ['sometimes', 'required', 'in:customer,supplier'],
            'roles' => ['sometimes', 'required', 'array', 'min:1', 'max:2'],
            'roles.*' => ['required', 'distinct', 'in:customer,supplier'],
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
