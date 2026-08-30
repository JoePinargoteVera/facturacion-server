<?php

namespace App\Http\Requests\Payable;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AgingReportRequest extends FormRequest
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
        $companyId = (string) $this->user()?->company_id;

        return [
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'partner_id' => ['nullable', 'uuid', Rule::exists('partners', 'id')->where('company_id', $companyId)],
            'status' => ['nullable', Rule::in(['open', 'partial', 'paid', 'overdue', 'cancelled'])],
            'source' => ['nullable', Rule::in(['purchase', 'expense'])],
        ];
    }
}
