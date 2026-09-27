<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoice;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class InvoiceItemsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    protected function prepareForValidation(): void
    {
        $items = collect((array) $this->input('items', []))
            ->map(function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                $item['product_id'] = $this->normalizeNullableString($item['product_id'] ?? null);
                $item['tax_id'] = $this->normalizeNullableString($item['tax_id'] ?? null);

                return $item;
            })
            ->all();

        $this->merge([
            'company_id' => (string) $this->user()?->company_id,
            'currency' => strtoupper(trim((string) $this->input('currency', 'USD'))),
            'items' => $items,
        ]);
    }

    /** @return array<string, mixed> */
    protected function invoiceItemRules(): array
    {
        $companyId = (string) $this->input('company_id', '');

        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'currency' => ['required', 'string', Rule::in(['USD'])],
            'subtotal' => ['prohibited'],
            'discount_total' => ['prohibited'],
            'tax_total' => ['prohibited'],
            'total' => ['prohibited'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => [
                'required', 'uuid',
                Rule::exists('products', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true)->where('type', '!=', 'raw_material'),
                ),
            ],
            'items.*.tax_id' => [
                'nullable', 'uuid',
                Rule::exists('taxes', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
            ],
            'items.*.description' => ['required', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'lte:999999999999.999999'],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,6', 'gte:0', 'lte:999999999999.999999'],
            'items.*.discount' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0', 'lte:9999999999999999.99'],
            'items.*.tax_included' => ['sometimes', 'boolean'],
            'items.*.subtotal' => ['prohibited'],
            'items.*.tax_amount' => ['prohibited'],
            'items.*.total' => ['prohibited'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.*.product_id.exists' => 'El producto debe estar activo, pertenecer a la empresa y no ser materia prima.',
            'items.*.product_id.required' => 'Selecciona un producto registrado para cada linea de la factura.',
            'items.*.tax_id.exists' => 'El impuesto debe estar activo y pertenecer a la empresa del usuario.',
            'items.*.quantity.decimal' => 'La cantidad admite hasta 6 decimales.',
            'items.*.unit_price.decimal' => 'El precio unitario admite hasta 6 decimales.',
            'items.*.discount.decimal' => 'El descuento admite hasta 2 decimales.',
        ];
    }

    protected function normalizeNullableString(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed === '' ? null : $trimmed;
    }
}
