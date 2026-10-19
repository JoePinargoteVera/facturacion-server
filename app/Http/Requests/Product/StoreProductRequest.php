<?php

namespace App\Http\Requests\Product;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
{
    private const UNIT_ID = '00000000-0000-0000-0000-000000000001';

    private const SERVICE_ID = '00000000-0000-0000-0000-000000000012';

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $type = (string) $this->input('type', 'product');
        $this->merge([
            'company_id' => $this->user()?->company_id,
            'sku' => $this->normalizedCode($this->input('sku'), true),
            'barcode' => $this->normalizedCode($this->input('barcode')),
            'type' => $type,
            'base_unit_id' => $this->input('base_unit_id') ?: ($type === 'service' ? self::SERVICE_ID : self::UNIT_ID),
            'track_inventory' => $type === 'service' ? false : $this->boolean('track_inventory', true),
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
            'barcode' => [
                'nullable', 'string', 'max:100',
                Rule::unique('products', 'barcode')->where('company_id', $this->input('company_id')),
            ],
            'category_id' => ['nullable', 'uuid', Rule::exists('categories', 'id')->where('company_id', $this->user()?->company_id)],
            'type' => ['nullable', Rule::in(config('allowed_values.product_types'))],
            'base_unit_id' => ['required', 'uuid', Rule::exists('units_of_measure', 'id')->where('active', true)],
            'track_inventory' => ['required', 'boolean'],
            'minimum_stock' => [Rule::requiredIf(fn () => $this->boolean('track_inventory')), 'nullable', 'numeric', 'decimal:0,6', 'gte:0'],
            'allow_fractional_quantity' => ['sometimes', 'boolean'],
            'track_batches' => ['sometimes', 'boolean'],
            'track_expiration' => ['sometimes', 'boolean'],
            'track_serial_numbers' => ['sometimes', 'boolean'],
            'active' => ['nullable', 'boolean'],
            'default_discount_percent' => ['nullable', 'numeric', 'gte:0', 'lte:100'],
            'tax_id' => ['nullable', 'uuid', Rule::exists('taxes', 'id')->where('company_id', $this->user()?->company_id)],
            'tax_included' => ['nullable', 'boolean'],
            'metadata' => ['nullable', 'array'],
            'price' => ['nullable', 'numeric', 'decimal:0,6', 'gte:0'],
            'price_type' => ['nullable', Rule::in(config('allowed_values.product_price_types'))],
            'price_starts_at' => ['nullable', 'date'],
            'price_ends_at' => ['nullable', 'date', 'after_or_equal:price_starts_at'],
            'currency' => ['nullable', 'string', 'max:5'],
            'cost' => ['prohibited'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'effective_from' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $tracksInventory = $this->boolean('track_inventory');
            if (! $tracksInventory && collect(['track_batches', 'track_expiration', 'track_serial_numbers'])->contains(fn (string $field) => $this->boolean($field))) {
                $validator->errors()->add('track_inventory', 'Lotes, caducidad y series requieren control de inventario.');
            }
            if ($this->boolean('track_expiration') && ! $this->boolean('track_batches')) {
                $validator->errors()->add('track_expiration', 'El control de caducidad requiere control por lotes.');
            }
            if ($this->boolean('track_serial_numbers') && $this->boolean('allow_fractional_quantity')) {
                $validator->errors()->add('track_serial_numbers', 'Los productos serializados no admiten cantidades fraccionarias.');
            }
            if ($this->filled('minimum_stock') && ! $this->boolean('allow_fractional_quantity')
                && ! preg_match('/^\d+(?:\.0{1,6})?$/', (string) $this->input('minimum_stock'))) {
                $validator->errors()->add('minimum_stock', 'El stock mínimo debe ser entero si el producto no admite fracciones.');
            }
        });
    }

    private function normalizedCode(mixed $value, bool $uppercase = false): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return $uppercase ? strtoupper(trim($value)) : trim($value);
    }
}
