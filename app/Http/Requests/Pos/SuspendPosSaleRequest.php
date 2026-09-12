<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use App\Http\Requests\Invoice\InvoiceItemsRequest;
use Illuminate\Validation\Rule;

final class SuspendPosSaleRequest extends InvoiceItemsRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->merge([
            'partner_id' => $this->normalizeNullableString($this->input('partner_id')),
            'is_final_consumer' => $this->boolean('is_final_consumer'),
        ]);
    }

    public function rules(): array
    {
        $companyId = (string) $this->input('company_id');

        return [
            ...$this->invoiceItemRules(),
            'cash_session_id' => ['required', 'uuid', Rule::exists('cash_sessions', 'id')->where('company_id', $companyId)],
            'is_final_consumer' => ['required', 'boolean'],
            'partner_id' => [
                Rule::requiredIf(fn (): bool => ! $this->boolean('is_final_consumer')),
                Rule::prohibitedIf(fn (): bool => $this->boolean('is_final_consumer')),
                'nullable', 'uuid', Rule::exists('partners', 'id')->where('company_id', $companyId),
            ],
            'note' => ['nullable', 'string', 'max:255'],
            'total' => ['required', 'numeric', 'decimal:0,2', 'gte:0'],
        ];
    }
}
