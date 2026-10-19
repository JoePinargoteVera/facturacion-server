<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use Illuminate\Database\Eloquent\Model;

/** Immutable specification. New catalogues reuse the store without changing it. */
final readonly class CatalogDefinition
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<string, 'asc'|'desc'>  $order
     * @param  array<string, mixed>  $defaults
     */
    public function __construct(
        public string $model,
        public array $order = ['name' => 'asc'],
        public array $defaults = [],
    ) {}
}
