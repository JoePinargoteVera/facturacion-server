<?php

declare(strict_types=1);

namespace App\Http\Requests\Cash;

use App\Domain\Cash\CashMovementType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCashMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->company_id !== null;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CashMovementType::class), function (string $attribute, mixed $value, \Closure $fail): void {
                if (($type = CashMovementType::tryFrom((string) $value)) && ! $type->isManual()) {
                    $fail('El tipo seleccionado no es un movimiento manual.');
                }
            }],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'reference' => ['nullable', 'string', 'max:255'],
        ];
    }
}
