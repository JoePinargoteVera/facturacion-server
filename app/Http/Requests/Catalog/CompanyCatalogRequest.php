<?php

declare(strict_types=1);

namespace App\Http\Requests\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

abstract class CompanyCatalogRequest extends FormRequest
{
    abstract protected function recordParameter(): string;

    public function authorize(): bool
    {
        if ($this->user()?->company_id === null) {
            return false;
        }
        $record = $this->record();
        abort_if($record !== null && (string) $record->company_id !== $this->companyId(), 404);

        return true;
    }

    public function companyId(): string
    {
        return (string) $this->user()?->company_id;
    }

    protected function record(): ?Model
    {
        $record = $this->route($this->recordParameter());

        return $record instanceof Model ? $record : null;
    }

    protected function presence(): string
    {
        return $this->isMethod('POST') ? 'required' : 'sometimes';
    }
}
