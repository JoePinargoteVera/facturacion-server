<?php

namespace App\Http\Requests\Purchase;

use Illuminate\Foundation\Http\FormRequest;

final class ReturnPurchaseRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'number' => ['required', 'string', 'max:100'],
            'return_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_item_id' => ['required', 'uuid', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0', 'max:999999999999.999999'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['number' => trim((string) $this->input('number'))]);
    }

    public function messages(): array
    {
        return [
            'items.*.quantity.decimal' => 'La cantidad a devolver admite hasta 6 decimales.',
        ];
    }
}
