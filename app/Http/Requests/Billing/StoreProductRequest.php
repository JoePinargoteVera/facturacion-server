<?php

namespace App\Http\Requests\Billing;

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

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('products', 'barcode')->where('company_id', $this->user()?->company_id)],
            'category_id' => [
                'nullable',
                'uuid',
                Rule::exists('categories', 'id')->where('company_id', $this->user()?->company_id),
            ],
            'price' => ['nullable', 'numeric', 'decimal:0,6', 'gte:0'],
            'cost' => ['nullable', 'numeric', 'decimal:0,6', 'gte:0'],
            'is_service' => ['nullable', 'boolean'],
            'base_unit_id' => ['required', 'uuid', Rule::exists('units_of_measure', 'id')->where('active', true)],
            'track_inventory' => ['required', 'boolean'],
            'allow_fractional_quantity' => ['sometimes', 'boolean'],
            'track_batches' => ['sometimes', 'boolean'],
            'track_expiration' => ['sometimes', 'boolean'],
            'track_serial_numbers' => ['sometimes', 'boolean'],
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
        $service = $this->boolean('is_service');
        $this->merge([
            'company_id' => $this->user()?->company_id,
            'sku' => $this->normalizedCode($this->input('sku'), true),
            'barcode' => $this->normalizedCode($this->input('barcode')),
            'base_unit_id' => $this->input('base_unit_id') ?: ($service ? self::SERVICE_ID : self::UNIT_ID),
            'track_inventory' => $service ? false : $this->boolean('track_inventory', true),
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->boolean('track_inventory') && collect(['track_batches', 'track_expiration', 'track_serial_numbers'])->contains(fn (string $field) => $this->boolean($field))) {
                $validator->errors()->add('track_inventory', 'Lotes, caducidad y series requieren control de inventario.');
            }
            if ($this->boolean('track_expiration') && ! $this->boolean('track_batches')) {
                $validator->errors()->add('track_expiration', 'El control de caducidad requiere control por lotes.');
            }
            if ($this->boolean('track_serial_numbers') && $this->boolean('allow_fractional_quantity')) {
                $validator->errors()->add('track_serial_numbers', 'Los productos serializados no admiten cantidades fraccionarias.');
            }
        });
    }

    private function normalizedCode(mixed $value, bool $uppercase = false): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : ($uppercase ? mb_strtoupper($value) : $value);
    }
}
