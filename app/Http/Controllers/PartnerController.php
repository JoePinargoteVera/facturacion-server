<?php

namespace App\Http\Controllers;

use App\Actions\Partner\CreatePartnerAction;
use App\Actions\Partner\UpdatePartnerAction;
use App\Http\Requests\Partner\StorePartnerRequest;
use App\Http\Requests\Partner\UpdatePartnerRequest;
use App\Models\Partner;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\Request;

class PartnerController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'role' => ['nullable', 'string', 'in:customer,supplier'],
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:250'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $partners = Partner::active()->with('roles')
            ->when($request->filled('role'), fn ($query) => $query->whereHas(
                'roles',
                fn ($roles) => $roles->where('role', $request->query('role'))->where('active', true),
            ))
            ->when($term !== '', function ($query) use ($term): void {
                $like = "%{$term}%";
                $query->where(function ($builder) use ($like): void {
                    $builder->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(identification, ?)) LIKE ?', ['', $like]);
                });
            })
            ->orderBy('name')->orderBy('id')
            ->when(isset($filters['page']), fn ($query) => $query->skip(((int) $filters['page'] - 1) * (int) ($filters['limit'] ?? 250)))
            ->limit((int) ($filters['limit'] ?? 250))->get()
            ->map(fn (Partner $partner) => SerializedData::serializePartner($partner));

        return ApiResponse::success('Partners obtenidos con exito', $partners);
    }

    public function create(StorePartnerRequest $request, CreatePartnerAction $action)
    {
        $data = $request->validated();
        $partner = $action->execute($data);

        return ApiResponse::success('Partner creado con exito', SerializedData::serializePartner($partner), 201);
    }

    public function show(mixed $id)
    {
        $partner = Partner::active()->with('roles')->where('id', $id)->firstOrFail();

        return ApiResponse::success('Partner obtenido con exito', SerializedData::serializePartner($partner));
    }

    public function edit(mixed $id, UpdatePartnerRequest $request, UpdatePartnerAction $action)
    {
        $partner = Partner::active()->where('id', $id)->firstOrFail();
        $updatedPartner = $action->execute($partner, $request->validated());

        return ApiResponse::success('Partner actualizado con exito', SerializedData::serializePartner($updatedPartner));
    }

    public function softDelete(mixed $id)
    {
        $partner = Partner::active()->where('id', $id)->firstOrFail();
        $partner->getConnection()->transaction(function () use ($partner): void {
            $partner->updateOrFail(['active' => false]);
            $partner->roles()->update(['active' => false]);
        });

        return ApiResponse::success('Partner eliminado con exito');
    }
}
