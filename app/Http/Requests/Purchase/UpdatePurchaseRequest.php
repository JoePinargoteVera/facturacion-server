<?php

namespace App\Http\Requests\Purchase;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePurchaseRequest extends FormRequest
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
        $companyId = (string) $this->user()?->company_id;

        return [
            'supplier_id' => [
                'sometimes',
                'required',
                'uuid',
                Rule::exists('partners', 'id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('active', true),
                ),
                Rule::exists('partner_roles', 'partner_id')->where(
                    fn ($query) => $query->where('company_id', $companyId)->where('role', 'supplier')->where('active', true),
                ),
            ],
            'warehouse_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'number' => ['sometimes', 'required', 'string', 'max:100'],
            'issue_date' => ['sometimes', 'required', 'date_format:Y-m-d'],
            'due_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'currency' => ['sometimes', Rule::in(['USD'])],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'required', 'array', 'min:1', 'max:200'],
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
        $prepared = [];
        if ($this->has('number')) {
            $prepared['number'] = trim((string) $this->input('number'));
        }
        if ($this->has('currency')) {
            $prepared['currency'] = strtoupper((string) $this->input('currency'));
        }
        $this->merge($prepared);
    }

    public function messages(): array
    {
        return [
            'items.*.quantity.decimal' => 'La cantidad admite hasta 6 decimales.',
            'items.*.unit_cost.decimal' => 'El costo admite hasta 6 decimales.',
        ];
    }
}
