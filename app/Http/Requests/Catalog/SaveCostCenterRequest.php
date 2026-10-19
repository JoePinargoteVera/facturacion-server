<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Validation\Rule;

final class SaveCostCenterRequest extends CompanyCatalogRequest
{
    protected function recordParameter(): string
    {
        return 'costCenter';
    }

    public function rules(): array
    {
        return [
            'code' => [$this->presence(), 'string', 'max:32', Rule::unique('cost_centers')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'name' => [$this->presence(), 'string', 'max:120', Rule::unique('cost_centers')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'description' => ['nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
