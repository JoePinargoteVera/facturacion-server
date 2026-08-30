<?php

namespace App\Http\Requests\User;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'company_id' => $this->input('company_id') ?? $this->user()?->company_id,
        ]);
    }

    public function rules(): array
    {
        return [
            'company_id' => ['required', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'active' => ['nullable', 'boolean'],
            'roles' => ['nullable', 'array'],
            'roles.*' => ['uuid', Rule::exists('roles', 'id')->where(fn (Builder $query) => $query
                ->where(fn (Builder $scope) => $scope
                    ->where('company_id', $this->user()?->company_id)
                    ->orWhere(fn (Builder $system) => $system->whereNull('company_id')->where('is_system', true))))],
        ];
    }
}
