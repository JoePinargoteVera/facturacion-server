<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Validation\Rule;

final class SaveExpenseCategoryRequest extends CompanyCatalogRequest
{
    protected function recordParameter(): string
    {
        return 'category';
    }

    public function rules(): array
    {
        return [
            'name' => [$this->presence(), 'string', 'max:120', Rule::unique('expense_categories')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
