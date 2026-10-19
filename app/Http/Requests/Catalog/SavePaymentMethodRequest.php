<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Validation\Rule;

final class SavePaymentMethodRequest extends CompanyCatalogRequest
{
    protected function recordParameter(): string
    {
        return 'paymentMethod';
    }

    public function rules(): array
    {
        return [
            'name' => [$this->presence(), 'string', 'min:2', 'max:100', Rule::unique('payment_methods')->where('company_id', $this->companyId())->ignore($this->record()?->id)],
            'sri_code' => [$this->presence(), Rule::in(['01', '15', '16', '17', '18', '19', '20', '21'])],
            'active' => [$this->presence(), 'boolean'],
            'type' => ['sometimes', Rule::in(['cash', 'bank_transfer', 'card', 'check', 'credit', 'other'])],
            'affects_cash' => ['sometimes', 'boolean'],
            'requires_reference' => ['sometimes', 'boolean'],
        ];
    }
}
