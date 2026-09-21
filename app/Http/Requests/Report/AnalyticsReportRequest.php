<?php

declare(strict_types=1);

namespace App\Http\Requests\Report;

use App\Domain\Reporting\ReportingPeriod;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AnalyticsReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'comparison' => ['sometimes', Rule::in(['previous', 'week', 'month', 'quarter', 'year'])],
            'view' => ['sometimes', Rule::in(['sales', 'products', 'customers', 'suppliers', 'expenses', 'profitability', 'payments', 'taxes', 'team'])],
            'from' => ['sometimes', 'date_format:Y-m-d', $this->validPeriod()],
            'to' => [
                'sometimes',
                'date_format:Y-m-d',
                'after_or_equal:from',
                $this->validPeriod(),
            ],
            'timezone' => ['sometimes', 'timezone'],
            'product_id' => ['sometimes', 'uuid', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'product_category_id' => ['sometimes', 'uuid', Rule::exists('categories', 'id')->where('company_id', $companyId)],
            'expense_category_id' => ['sometimes', 'uuid', Rule::exists('expense_categories', 'id')->where('company_id', $companyId)],
            'customer_id' => ['sometimes', 'uuid', Rule::exists('partner_roles', 'partner_id')->where(
                fn ($query) => $query->where('company_id', $companyId)->where('role', 'customer')->where('active', true),
            )],
            'supplier_id' => ['sometimes', 'uuid', Rule::exists('partner_roles', 'partner_id')->where(
                fn ($query) => $query->where('company_id', $companyId)->where('role', 'supplier')->where('active', true),
            )],
            'user_id' => ['sometimes', 'uuid', Rule::exists('users', 'id')->where('company_id', $companyId)],
            'warehouse_id' => ['sometimes', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            'payment_method' => ['sometimes', 'string', 'max:32'],
            'inactive_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'timezone' => $this->input('timezone', config('app.timezone', 'UTC')),
            'inactive_days' => $this->integer('inactive_days', 60),
        ]);
    }

    private function validPeriod(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                ReportingPeriod::fromFilters([
                    'from' => $this->input('from'),
                    'to' => $this->input('to'),
                    'timezone' => $this->input('timezone', config('app.timezone', 'UTC')),
                ]);
            } catch (\Throwable $exception) {
                $fail($exception->getMessage());
            }
        };
    }
}
