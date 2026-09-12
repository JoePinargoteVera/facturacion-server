<?php

declare(strict_types=1);

namespace App\Http\Requests\CustomerPortal;

use Illuminate\Foundation\Http\FormRequest;

final class DocumentIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:80'],
            'type' => ['nullable', 'in:invoice,credit_note'],
            'status' => ['nullable', 'in:authorized,paid,partial,unpaid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
