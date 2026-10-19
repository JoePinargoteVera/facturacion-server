<?php

declare(strict_types=1);

namespace App\Http\Requests\Cash;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCashRegisterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    protected function prepareForValidation(): void
    {
        $code = $this->input('code');
        if (is_string($code)) {
            $this->merge(['code' => strtoupper(trim($code)) ?: null]);
        }
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;
        $registerId = $this->route('cashRegister')?->id;

        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'code' => ['nullable', 'string', 'min:1', 'max:40', Rule::unique('cash_registers', 'code')->where('company_id', $companyId)->ignore($registerId)],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)->where('active', true)],
            'establishment' => ['nullable', 'regex:/^\d{3}$/'],
            'emission_point' => ['nullable', 'regex:/^\d{3}$/'],
            'active' => ['required', 'boolean'],
            'settings' => ['nullable', 'array:difference_tolerance,denominations,receipt_width_mm'],
            'settings.difference_tolerance' => ['sometimes', 'numeric', 'decimal:0,2', 'gte:0', 'max:999999.99'],
            'settings.denominations' => ['sometimes', 'array', 'max:30'],
            'settings.denominations.*' => ['numeric', 'gt:0', 'max:1000', 'distinct:strict'],
            'settings.receipt_width_mm' => ['sometimes', 'integer', Rule::in([58, 80])],
        ];
    }
}
