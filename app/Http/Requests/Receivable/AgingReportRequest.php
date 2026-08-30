<?php

declare(strict_types=1);

namespace App\Http\Requests\Receivable;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AgingReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $companyId = (string) $this->user()?->company_id;

        return [
            'as_of' => ['nullable', 'date_format:Y-m-d'],
            'partner_id' => [
                'nullable', 'uuid',
                Rule::exists('partners', 'id')->where('company_id', $companyId),
            ],
            'status' => ['nullable', Rule::in(['open', 'partial', 'paid', 'overdue', 'cancelled'])],
        ];
    }
}
