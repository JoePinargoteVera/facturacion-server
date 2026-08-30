<?php

namespace App\Http\Requests\Expense;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = $this->user()?->company_id;

        return [
            'expense_category_id' => ['sometimes', 'uuid', Rule::exists('expense_categories', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'partner_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('partners', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'cost_center_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('cost_centers', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'string', 'max:255'],
            'expense_date' => ['sometimes', 'date'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'subtotal' => ['sometimes', 'decimal:0,2', 'min:0'],
            'tax_total' => ['sometimes', 'decimal:0,2', 'min:0'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }
}
