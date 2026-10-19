<?php

declare(strict_types=1);

namespace App\Http\Requests\Promotion;

use App\Http\Requests\Catalog\CompanyCatalogRequest;
use Illuminate\Validation\Rule;

final class SavePromotionRequest extends CompanyCatalogRequest
{
    protected function recordParameter(): string
    {
        return 'promotion';
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:1000'],
            'active' => ['required', 'boolean'], 'scope' => ['required', Rule::in(['all', 'product', 'category'])],
            'product_id' => ['required_if:scope,product', 'nullable', 'uuid', Rule::exists('products', 'id')->where('company_id', $this->companyId())],
            'category_id' => ['required_if:scope,category', 'nullable', 'uuid', Rule::exists('categories', 'id')->where('company_id', $this->companyId())],
            'festivity_id' => ['nullable', 'uuid', Rule::exists('festivities', 'id')->where('company_id', $this->companyId())],
            'kind' => ['required', Rule::in(['percent', 'fixed', 'bundle', 'loyalty'])],
            'value' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'buy_quantity' => ['required_if:kind,bundle', 'nullable', 'integer', 'min:1', 'lt:get_quantity'],
            'get_quantity' => ['required_if:kind,bundle', 'nullable', 'integer', 'min:2'],
            'required_purchases' => ['required_if:kind,loyalty', 'nullable', 'integer', 'min:1'],
            'starts_at' => ['required', 'date'], 'ends_at' => ['required', 'date', 'after:starts_at'],
            'weekdays' => ['nullable', 'array', 'min:1', 'max:7'],
            'weekdays.*' => ['integer', 'between:1,7', 'distinct'],
            'time_from' => ['nullable', 'date_format:H:i'], 'time_to' => ['nullable', 'date_format:H:i'],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:1000'],
        ];
    }

    protected function passedValidation(): void
    {
        if (in_array($this->input('kind'), ['percent', 'loyalty'], true) && (float) $this->input('value') > 100) {
            abort(422, 'El porcentaje no puede superar 100.');
        }
    }
}
