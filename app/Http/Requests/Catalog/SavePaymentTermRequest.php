<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Validation\Rule;

final class SavePaymentTermRequest extends CompanyCatalogRequest
{
    protected function recordParameter(): string
    {
        return 'paymentTerm';
    }

    public function rules(): array
    {
        return [
            'name' => [$this->presence(), 'string', 'min:2', 'max:100', Rule::unique('payment_terms')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'days' => [$this->presence(), 'integer', 'min:1', 'max:3650', Rule::unique('payment_terms')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'active' => [$this->presence(), 'boolean'],
        ];
    }
}
