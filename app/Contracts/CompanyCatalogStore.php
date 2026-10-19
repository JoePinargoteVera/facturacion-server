<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Domain\Catalog\CatalogDefinition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

interface CompanyCatalogStore
{
    /** @return Collection<int, Model> */
    public function all(CatalogDefinition $definition, string $companyId): Collection;

    /** @param array<string, mixed> $attributes */
    public function create(CatalogDefinition $definition, string $companyId, array $attributes): Model;

    /** @param array<string, mixed> $attributes */
    public function update(Model $record, string $companyId, array $attributes): Model;
}
