<?php

namespace App\Http\Requests\Warehouse;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateWarehouseRequest extends FormRequest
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
        $warehouse = $this->route('warehouse');
        $companyId = (string) $this->user()?->company_id;

        return [
            'name' => [
                'sometimes', 'required', 'string', 'max:255',
                Rule::unique('warehouses')->where('company_id', $companyId)->ignore($warehouse?->id),
            ],
            'location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre de la bodega es obligatorio.',
            'name.unique' => 'Ya existe una bodega con este nombre.',
            'name.max' => 'El nombre no puede exceder 255 caracteres.',
        ];
    }
}
