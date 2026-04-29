<?php

namespace App\Http\Requests\Partner;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePartnerRequest extends FormRequest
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
        return [
            'type' => 'required|in:customer,supplier',
            'name' => 'required|string|max:255',
            'identification_type' => 'nullable|string|max:255',
            'identification' => 'nullable|string|max:255|unique:partners',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:255',
            'address' => 'nullable|string',
            'active' => 'boolean|default:true',
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'El tipo de partner es requerido.',
            'type.in' => 'El tipo debe ser cliente o proveedor.',
            'name.required' => 'El nombre es requerido.',
            'identification.unique' => 'La identificación ya existe.',
            'email.email' => 'El email debe ser válido.',
        ];
    }
}
