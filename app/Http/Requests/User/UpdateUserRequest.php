<?php

namespace App\Http\Requests\User;

use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $id = (string) $this->route('id');

        return [
            'company_id' => ['sometimes', 'uuid', Rule::in([(string) $this->user()?->company_id])],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'email', 'max:255', 'unique:users,email,'.$id],
            'password' => ['sometimes', 'nullable', 'string', 'min:6'],
            'active' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['uuid', Rule::exists('roles', 'id')->where(fn (Builder $query) => $query
                ->where(fn (Builder $scope) => $scope
                    ->where('company_id', $this->user()?->company_id)
                    ->orWhere(fn (Builder $system) => $system->whereNull('company_id')->where('is_system', true))))],
        ];
    }
}
