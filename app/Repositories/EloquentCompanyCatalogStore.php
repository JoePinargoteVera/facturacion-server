<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class EloquentCompanyCatalogStore implements CompanyCatalogStore
{
    public function all(CatalogDefinition $definition, string $companyId): Collection
    {
        $query = $definition->model::query()->where('company_id', $companyId);
        foreach ($definition->order as $column => $direction) {
            $query->orderBy($column, $direction);
        }

        return $query->get();
    }

    public function create(CatalogDefinition $definition, string $companyId, array $attributes): Model
    {
        return $definition->model::query()->create([
            ...$definition->defaults,
            ...$attributes,
            'company_id' => $companyId,
        ]);
    }

    public function update(Model $record, string $companyId, array $attributes): Model
    {
        abort_unless((string) $record->company_id === $companyId, 404);
        // The company is an execution context, never an editable catalogue field.
        unset($attributes['company_id']);
        $record->fill($attributes)->save();

        return $record->fresh() ?? $record;
    }
}
