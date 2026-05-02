<?php

namespace App\Http\Requests\Product;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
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
            'name' => ['required','string','max:255','unique:products'],
            'description' => ['nullable','string'],
            'sku' => ['nullable','string','max:255','unique:products'],
            'category_id' => ['nullable','uuid','exists:categories,id'],
            'price' => ['nullable','numeric','min:0'],
            'cost' => ['nullable','numeric','min:0'],
            'is_service' => ['boolean','default:false'],
            'active' => ['boolean','default:true'],
        ];
    }

    // public function messages(): array
    // {
    //     return [

    //     ]
    // }
}
