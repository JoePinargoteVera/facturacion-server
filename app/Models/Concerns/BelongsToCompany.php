<?php

namespace App\Models\Concerns;

use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

trait BelongsToCompany
{
    protected static function bootBelongsToCompany(): void
    {
        static::addGlobalScope('company', function (Builder $builder): void {
            $companyId = app(TenantContext::class)->idOrNull();
            if ($companyId !== null) {
                $builder->where(
                    $builder->getModel()->qualifyColumn('company_id'),
                    $companyId,
                );
            }
        });

        static::creating(function (Model $model): void {
            $companyId = app(TenantContext::class)->idOrNull();
            $inferredCompanyId = method_exists($model, 'tenantCompanyIdForCreation')
                ? $model->tenantCompanyIdForCreation()
                : null;

            if ($companyId === null) {
                if ($model->getAttribute('company_id') === null && $inferredCompanyId !== null) {
                    $model->setAttribute('company_id', $inferredCompanyId);
                }

                return;
            }

            if ($inferredCompanyId !== null && $inferredCompanyId !== $companyId) {
                throw new AuthorizationException('La relacion indicada pertenece a otra empresa.');
            }

            if ($model->getAttribute('company_id') === null) {
                $model->setAttribute('company_id', $companyId);

                return;
            }

            if ((string) $model->getAttribute('company_id') !== $companyId) {
                throw new AuthorizationException('No se puede asociar un recurso a otra empresa.');
            }
        });

        static::updating(function (Model $model): void {
            $companyId = app(TenantContext::class)->idOrNull();
            if ($companyId !== null && (string) $model->getAttribute('company_id') !== $companyId) {
                throw new AuthorizationException('No se puede transferir un recurso a otra empresa.');
            }
        });
    }
}
