<?php

namespace App\Http\Requests\Stock;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreStockRequest extends FormRequest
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
            'warehouse_id' => 'required|uuid|exists:warehouses,id',
            'product_id' => 'required|uuid|exists:products,id',
            'quantity' => 'required|integer|min:0',
            'reserved' => 'nullable|integer|min:0',
            'available' => 'nullable|integer|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'warehouse_id.required' => 'El almacén es requerido.',
            'warehouse_id.exists' => 'El almacén seleccionado no existe.',
            'product_id.required' => 'El producto es requerido.',
            'product_id.exists' => 'El producto seleccionado no existe.',
            'quantity.required' => 'La cantidad es requerida.',
            'quantity.integer' => 'La cantidad debe ser un número entero.',
        ];
    }
}
