<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'category_id' => [
                'nullable',
                'uuid',
                Rule::exists('categories', 'id')->where('company_id', $this->user()?->company_id),
            ],
            'price' => ['nullable', 'numeric', 'gte:0'],
            'cost' => ['nullable', 'numeric', 'gte:0'],
            'is_service' => ['nullable', 'boolean'],
            'tax_id' => [
                'nullable',
                'uuid',
                Rule::exists('taxes', 'id')->where('company_id', $this->user()?->company_id),
            ],
            'tax_included' => ['nullable', 'boolean'],
            'currency' => ['nullable', 'string', 'max:5'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->user()?->company_id,
        ]);
    }
}
