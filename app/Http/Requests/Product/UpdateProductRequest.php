<?php

namespace App\Http\Requests\Product;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProductRequest extends FormRequest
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
        $productId = $this->route('product');

        return [
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'sku' => 'nullable|string|max:255|unique:products,sku,' . $productId,
            'category_id' => 'nullable|uuid|exists:categories,id',
            'price' => 'nullable|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'is_service' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'El nombre del producto es requerido.',
            'name.max' => 'El nombre no puede exceder 255 caracteres.',
            'sku.unique' => 'El SKU ya existe.',
            'category_id.exists' => 'La categoría seleccionada no existe.',
            'price.numeric' => 'El precio debe ser un número.',
            'cost.numeric' => 'El costo debe ser un número.',
        ];
    }
}
