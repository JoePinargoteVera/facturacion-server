<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = (string) $this->route('id');
        $companyId = $this->user()?->company_id;

        return [
            'company_id' => ['sometimes', 'uuid', Rule::in([(string) $companyId])],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'sku' => [
                'sometimes',
                'nullable',
                'string',
                'max:100',
                Rule::unique('products', 'sku')
                    ->ignore($id)
                    ->where(fn ($query) => $query->where('company_id', $companyId)),
            ],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:100'],
            'category_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'type' => ['sometimes', 'in:product,service'],
            'active' => ['sometimes', 'boolean'],
            'default_discount_percent' => ['sometimes', 'nullable', 'numeric', 'gte:0', 'lte:100'],
            'tax_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('taxes', 'id')->where('company_id', $companyId)],
            'tax_included' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'price' => ['sometimes', 'nullable', 'numeric', 'gte:0'],
            'price_type' => ['sometimes', 'nullable', 'in:sale,wholesale,special'],
            'price_starts_at' => ['sometimes', 'nullable', 'date'],
            'price_ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:price_starts_at'],
            'currency' => ['sometimes', 'nullable', 'string', 'max:5'],
            'cost' => ['sometimes', 'nullable', 'numeric', 'gte:0'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('sku'))) {
            $this->merge(['sku' => strtoupper(trim($this->input('sku')))]);
        }
    }
}
