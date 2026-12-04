<?php

declare(strict_types=1);

namespace App\Http\Requests\CreditNote;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCreditNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['reason' => preg_replace('/\s+/u', ' ', trim((string) $this->input('reason', '')))]);
    }

    public function rules(): array
    {
        return [
            'original_document_id' => ['required', 'uuid'],
            'kind' => ['required', Rule::in(['return', 'discount', 'cancellation'])],
            'reason' => ['required', 'string', 'min:5', 'max:300'],
            'issue_now' => ['sometimes', 'boolean'],
            'restock' => ['sometimes', 'boolean'],
            'pos_refund_id' => ['nullable', 'uuid'],
            'items' => [Rule::requiredIf(fn () => ! $this->filled('pos_refund_id') && $this->input('kind') !== 'cancellation'), 'array', 'max:500'],
            'items.*.document_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required_if:kind,return', 'nullable', 'numeric', 'decimal:0,6', 'gt:0'],
            'items.*.base_amount' => ['required_if:kind,discount', 'nullable', 'numeric', 'decimal:0,2', 'gt:0'],
            'subtotal' => ['prohibited'], 'tax_total' => ['prohibited'], 'total' => ['prohibited'],
            'items.*.tax_rate' => ['prohibited'], 'items.*.tax_amount' => ['prohibited'],
        ];
    }
}
