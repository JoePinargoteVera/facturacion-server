<?php

namespace App\Http\Requests\DigitalCertificate;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDigitalCertificateRequest extends FormRequest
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
            'certificate_path' => 'sometimes|required|string|max:255',
            'private_key_path' => 'sometimes|required|string|max:255',
            'password' => 'nullable|string',
            'expiration_date' => 'sometimes|required|date',
            'active' => 'boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'certificate_path.required' => 'La ruta del certificado es requerida.',
            'private_key_path.required' => 'La ruta de la clave privada es requerida.',
            'expiration_date.required' => 'La fecha de vencimiento es requerida.',
            'expiration_date.date' => 'La fecha debe ser válida.',
        ];
    }
}
