<?php

declare(strict_types=1);

namespace App\Actions\Catalog;

use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use Illuminate\Database\Eloquent\Model;

final readonly class SaveCompanyCatalog
{
    public function __construct(private CompanyCatalogStore $store) {}

    /** @param array<string, mixed> $attributes */
    public function execute(CatalogDefinition $definition, string $companyId, array $attributes, ?Model $record = null): Model
    {
        abort_if($companyId === '', 403, 'El usuario no tiene una empresa asignada.');
        if ($record !== null) {
            abort_unless($record instanceof $definition->model, 404);

            return $this->store->update($record, $companyId, $attributes);
        }

        return $this->store->create($definition, $companyId, $attributes);
    }
}
