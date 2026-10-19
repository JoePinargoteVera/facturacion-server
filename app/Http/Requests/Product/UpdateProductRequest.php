<?php

namespace App\Http\Requests\Product;

use App\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    private const SERVICE_ID = '00000000-0000-0000-0000-000000000012';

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
            'barcode' => [
                'sometimes', 'nullable', 'string', 'max:100',
                Rule::unique('products', 'barcode')->ignore($id)->where('company_id', $companyId),
            ],
            'category_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'type' => ['sometimes', Rule::in(config('allowed_values.product_types'))],
            'base_unit_id' => ['sometimes', 'required', 'uuid', Rule::exists('units_of_measure', 'id')->where('active', true)],
            'track_inventory' => ['sometimes', 'boolean'],
            'minimum_stock' => ['sometimes', 'required', 'numeric', 'decimal:0,6', 'gte:0'],
            'allow_fractional_quantity' => ['sometimes', 'boolean'],
            'track_batches' => ['sometimes', 'boolean'],
            'track_expiration' => ['sometimes', 'boolean'],
            'track_serial_numbers' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'default_discount_percent' => ['sometimes', 'nullable', 'numeric', 'gte:0', 'lte:100'],
            'tax_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('taxes', 'id')->where('company_id', $companyId)],
            'tax_included' => ['sometimes', 'boolean'],
            'metadata' => ['sometimes', 'nullable', 'array'],
            'price' => ['sometimes', 'nullable', 'numeric', 'decimal:0,6', 'gte:0'],
            'price_type' => ['sometimes', 'nullable', Rule::in(config('allowed_values.product_price_types'))],
            'price_starts_at' => ['sometimes', 'nullable', 'date'],
            'price_ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:price_starts_at'],
            'currency' => ['sometimes', 'nullable', 'string', 'max:5'],
            'cost' => ['prohibited'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];
        foreach (['sku', 'barcode'] as $field) {
            if ($this->exists($field)) {
                $value = is_string($this->input($field)) ? trim($this->input($field)) : null;
                $normalized[$field] = $value === '' ? null : ($field === 'sku' ? strtoupper((string) $value) : $value);
            }
        }
        if ($this->input('type') === 'service') {
            $normalized['track_inventory'] = false;
            $normalized['base_unit_id'] = $this->input('base_unit_id') ?: self::SERVICE_ID;
        }
        $this->merge($normalized);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $product = Product::query()->whereKey((string) $this->route('id'))->first();
            if (! $product) {
                return;
            }

            $value = fn (string $field): bool => $this->exists($field)
                ? $this->boolean($field)
                : (bool) $product->{$field};
            $tracksInventory = $value('track_inventory') && ($this->input('type', $product->type) !== 'service');
            if (! $tracksInventory && collect(['track_batches', 'track_expiration', 'track_serial_numbers'])->contains($value)) {
                $validator->errors()->add('track_inventory', 'Lotes, caducidad y series requieren control de inventario.');
            }
            if ($value('track_expiration') && ! $value('track_batches')) {
                $validator->errors()->add('track_expiration', 'El control de caducidad requiere control por lotes.');
            }
            if ($value('track_serial_numbers') && $value('allow_fractional_quantity')) {
                $validator->errors()->add('track_serial_numbers', 'Los productos serializados no admiten cantidades fraccionarias.');
            }
            if ($this->filled('minimum_stock') && ! $value('allow_fractional_quantity')
                && ! preg_match('/^\d+(?:\.0{1,6})?$/', (string) $this->input('minimum_stock'))) {
                $validator->errors()->add('minimum_stock', 'El stock mínimo debe ser entero si el producto no admite fracciones.');
            }
        });
    }
}
