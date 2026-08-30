<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->user()?->company_id,
            'sku' => is_string($this->input('sku')) ? strtoupper(trim($this->input('sku'))) : $this->input('sku'),
        ]);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sku' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('products', 'sku')->where('company_id', $this->input('company_id')),
            ],
            'barcode' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'uuid', Rule::exists('categories', 'id')->where('company_id', $this->user()?->company_id)],
            'type' => ['nullable', 'in:product,service'],
            'active' => ['nullable', 'boolean'],
            'default_discount_percent' => ['nullable', 'numeric', 'gte:0', 'lte:100'],
            'tax_id' => ['nullable', 'uuid', Rule::exists('taxes', 'id')->where('company_id', $this->user()?->company_id)],
            'tax_included' => ['nullable', 'boolean'],
            'metadata' => ['nullable', 'array'],
            'price' => ['nullable', 'numeric', 'gte:0'],
            'price_type' => ['nullable', 'in:sale,wholesale,special'],
            'price_starts_at' => ['nullable', 'date'],
            'price_ends_at' => ['nullable', 'date', 'after_or_equal:price_starts_at'],
            'currency' => ['nullable', 'string', 'max:5'],
            'cost' => ['nullable', 'numeric', 'gte:0'],
            'effective_from' => ['nullable', 'date'],
        ];
    }
}
