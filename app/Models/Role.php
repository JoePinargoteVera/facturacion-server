<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\HasActive;
use App\Tenancy\TenantContext;
use Database\Factories\RolesFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    /** @use HasFactory<RolesFactory> */
    use Auditable, HasActive, HasFactory, HasUuids;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'name',
        'company_id',
        'description',
        'active',
        'is_system',
    ];

    protected $casts = [
        'active' => 'boolean',
        'is_system' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('tenant_roles', function (Builder $query): void {
            $companyId = app(TenantContext::class)->idOrNull();
            if ($companyId !== null) {
                $query->where(function (Builder $scope) use ($companyId): void {
                    $scope->where('company_id', $companyId)
                        ->orWhere(fn (Builder $system) => $system
                            ->whereNull('company_id')
                            ->where('is_system', true));
                });
            }
        });

        static::creating(function (Role $role): void {
            $companyId = app(TenantContext::class)->idOrNull();
            if ($companyId !== null && ! $role->is_system) {
                $role->company_id = $companyId;
            } elseif ($companyId === null && $role->company_id === null) {
                $role->is_system = true;
            }
        });

        static::updating(function (Role $role): void {
            if ($role->is_system && $role->isDirty()) {
                throw new AuthorizationException('Los roles del sistema son inmutables.');
            }
        });
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'user_roles');
    }

    public function permissions()
    {
        return $this->belongsToMany(Permission::class, 'role_permissions');
    }
}
