<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RefundPosSaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'cash_session_id' => ['required', 'uuid', Rule::exists('cash_sessions', 'id')->where('company_id', $companyId)],
            'payment_method_id' => ['required', 'uuid', Rule::exists('payment_methods', 'id')->where('company_id', $companyId)->where('active', true)],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:255'],
            'restock' => ['required', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.document_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999999.999999'],
        ];
    }
}
