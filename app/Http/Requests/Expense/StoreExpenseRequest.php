<?php

namespace App\Http\Requests\Expense;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExpenseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = $this->user()?->company_id;

        return [
            'expense_category_id' => ['required', 'uuid', Rule::exists('expense_categories', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'partner_id' => ['nullable', 'uuid', Rule::exists('partners', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'cost_center_id' => ['nullable', 'uuid', Rule::exists('cost_centers', 'id')->where(fn ($query) => $query->where('company_id', $companyId)->where('active', true))],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'description' => ['required', 'string', 'max:255'],
            'expense_date' => ['required', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:expense_date'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'subtotal' => ['required', 'decimal:0,2', 'min:0'],
            'tax_total' => ['nullable', 'decimal:0,2', 'min:0'],
            'paid_amount' => ['nullable', 'decimal:0,2', 'min:0'],
            'paid_at' => ['required_with:paid_amount', 'date'],
            'payment_method' => ['required_with:paid_amount', Rule::in(['cash', 'transfer', 'card', 'debit', 'other'])],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'recurrence' => ['nullable', 'array'],
            'recurrence.enabled' => ['required_with:recurrence', 'boolean'],
            'recurrence.frequency' => ['required_if:recurrence.enabled,true', Rule::in(['weekly', 'monthly', 'yearly'])],
            'recurrence.interval' => ['nullable', 'integer', 'min:1', 'max:52'],
            'recurrence.due_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'recurrence.next_run_date' => ['required_if:recurrence.enabled,true', 'date', 'after_or_equal:expense_date'],
            'recurrence.ends_at' => ['nullable', 'date', 'after_or_equal:recurrence.next_run_date'],
        ];
    }
}
