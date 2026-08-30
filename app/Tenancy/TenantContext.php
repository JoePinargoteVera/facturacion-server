<?php

declare(strict_types=1);

namespace App\Tenancy;

use Closure;
use LogicException;

final class TenantContext
{
    private ?string $companyId = null;

    public function activate(string $companyId): void
    {
        if ($companyId === '') {
            throw new LogicException('El contexto tenant requiere una empresa valida.');
        }

        $this->companyId = $companyId;
    }

    public function clear(): void
    {
        $this->companyId = null;
    }

    public function id(): string
    {
        return $this->companyId
            ?? throw new LogicException('No existe un tenant activo para esta operacion.');
    }

    public function idOrNull(): ?string
    {
        return $this->companyId;
    }

    public function active(): bool
    {
        return $this->companyId !== null;
    }

    public function run(string $companyId, Closure $operation): mixed
    {
        $previous = $this->companyId;
        $this->activate($companyId);

        try {
            return $operation();
        } finally {
            $this->companyId = $previous;
        }
    }
}
