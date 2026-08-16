<?php

namespace App\Http\Requests\Invoice;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInvoiceRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $companyId = $this->user()?->company_id
            ? (string) $this->user()->company_id
            : $this->normalizeNullableString($this->input('company_id'));

        $items = collect((array) $this->input('items', []))
            ->map(function (mixed $item): mixed {
                if (!is_array($item)) {
                    return $item;
                }

                $item['product_id'] = $this->normalizeNullableString($item['product_id'] ?? null);
                $item['tax_id'] = $this->normalizeNullableString($item['tax_id'] ?? null);

                return $item;
            })
            ->all();

        $this->merge([
            'company_id' => $companyId,
            'partner_id' => $this->normalizeNullableString($this->input('partner_id')),
            'items' => $items,
        ]);
    }

    private function normalizeNullableString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return $value === null ? null : (string) $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $companyId = (string) $this->input('company_id', '');

        return [
            'company_id' => ['required', 'uuid', 'exists:companies,id'],
            'partner_id' => [
                'required',
                'uuid',
                Rule::exists('partners', 'id')
                    ->where(fn($query) => $query
                        ->where('company_id', $companyId)
                        ->where('active', true)),
            ],
            'issue_date' => ['nullable', 'date'],
            'currency' => ['nullable', 'string', 'max:5'],
            'issue_now' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => [
                'nullable',
                'uuid',
                Rule::exists('products', 'id')
                    ->where(fn($query) => $query
                        ->where('company_id', $companyId)
                        ->where('active', true)),
            ],
            'items.*.tax_id' => [
                'nullable',
                'uuid',
                Rule::exists('taxes', 'id')
                    ->where(fn($query) => $query
                        ->where('company_id', $companyId)
                        ->where('active', true)),
            ],
            'items.*.description' => ['required', 'string', 'max:1000'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'gte:0'],
            'items.*.discount' => ['nullable', 'numeric', 'gte:0'],
        ];
    }

    public function messages(): array
    {
        return [
            'partner_id.exists' => 'El cliente debe estar activo y pertenecer a la compania del usuario.',
            'items.*.product_id.exists' => 'El producto debe estar activo y pertenecer a la compania del usuario.',
            'items.*.tax_id.exists' => 'El impuesto debe estar activo y pertenecer a la compania del usuario.',
        ];
    }
}
