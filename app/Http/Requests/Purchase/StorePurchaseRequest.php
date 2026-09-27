<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchase;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'supplier_id' => [
                'required',
                'uuid',
                Rule::exists('partners', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
                Rule::exists('partner_roles', 'partner_id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('role', 'supplier')->where('active', true),
                ),
            ],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'number' => ['required', 'string', 'max:100'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'currency' => ['sometimes', Rule::in(['USD'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['nullable', 'uuid', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.tax_id' => ['nullable', 'uuid', Rule::exists('taxes', 'id')->where('company_id', $companyId)],
            'items.*.warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999999.999999'],
            'items.*.unit_cost' => ['required', 'numeric', 'decimal:0,6', 'gte:0', 'max:999999999999.999999'],
            'items.*.discount' => ['sometimes', 'numeric', 'decimal:0,2', 'gte:0', 'max:999999999999.99'],
            'items.*.batch_code' => ['nullable', 'string', 'max:100'],
            'items.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'number' => is_string($this->input('number')) ? trim($this->input('number')) : $this->input('number'),
            'currency' => strtoupper((string) $this->input('currency', 'USD')),
        ]);
    }

    public function messages(): array
    {
        return [
            'items.*.quantity.decimal' => 'La cantidad admite hasta 6 decimales.',
            'items.*.unit_cost.decimal' => 'El costo admite hasta 6 decimales.',
        ];
    }
}
