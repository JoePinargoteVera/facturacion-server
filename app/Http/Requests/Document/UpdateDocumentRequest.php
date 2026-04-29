<?php

namespace App\Http\Requests\Document;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDocumentRequest extends FormRequest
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
            'type' => 'sometimes|required|in:invoice,credit_note,debit_note',
            'number' => 'sometimes|required|string|max:255',
            'partner_id' => 'nullable|uuid|exists:partners,id',
            'issue_date' => 'sometimes|required|date',
            'status' => 'sometimes|required|in:draft,issued,authorized,cancelled',
            'currency' => 'sometimes|required|string|size:3',
            'active' => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'type.required' => 'El tipo de documento es requerido.',
            'type.in' => 'El tipo debe ser factura, nota de crédito o nota de débito.',
            'number.required' => 'El número de documento es requerido.',
            'partner_id.exists' => 'El cliente/proveedor seleccionado no existe.',
            'issue_date.required' => 'La fecha de emisión es requerida.',
            'issue_date.date' => 'La fecha debe ser válida.',
            'status.required' => 'El estado es requerido.',
        ];
    }
}
