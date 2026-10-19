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
        if ($identificationType !== null) {
            $prepared['identification_type'] = $identificationType;
        }
        if (! $this->has('roles') && $this->filled('type')) {
            $prepared['roles'] = [$this->input('type')];
        }
        $this->merge($prepared);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'type' => ['sometimes', 'required', Rule::in(config('allowed_values.partner_types'))],
            'roles' => ['sometimes', 'required', 'array', 'min:1', 'max:'.count(config('allowed_values.partner_types'))],
            'roles.*' => ['required', 'distinct', Rule::in(config('allowed_values.partner_types'))],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'identification_type' => ['sometimes', 'nullable', Rule::in(config('allowed_values.identification_types'))],
            'identification' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
