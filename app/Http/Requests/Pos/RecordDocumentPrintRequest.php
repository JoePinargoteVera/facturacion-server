<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class RecordDocumentPrintRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    public function rules(): array
    {
        return [
            'document_kind' => ['required', Rule::in(config('allowed_values.print_kinds'))],
            'paper_width_mm' => ['nullable', 'integer', Rule::in(config('allowed_values.print_widths_mm'))],
        ];
    }
}
