<?php

namespace App\Http\Controllers;

use App\Actions\Warehouse\CreateWarehouseAction;
use App\Actions\Warehouse\UpdateWarehouseAction;
use App\Http\Requests\Warehouse\StoreWarehouseRequest;
use App\Http\Requests\Warehouse\UpdateWarehouseRequest;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WarehouseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive');

        $items = Warehouse::query()
            ->when(! $includeInactive, fn ($query) => $query->where('active', true))
            ->orderByDesc('active')
            ->orderBy('name')
            ->get()
            ->map(fn (Warehouse $warehouse): array => $this->serialize($warehouse));

        return response()->json(['data' => $items]);
    }

    public function store(StoreWarehouseRequest $request, CreateWarehouseAction $action): JsonResponse
    {
        $warehouse = $action->execute($request->validated());

        return response()->json([
            'message' => 'Bodega creada.',
            'data' => $this->serialize($warehouse),
        ], 201);
    }

    public function update(
        UpdateWarehouseRequest $request,
        Warehouse $warehouse,
        UpdateWarehouseAction $action,
    ): JsonResponse {
        abort_unless((string) $warehouse->company_id === (string) $request->user()?->company_id, 404);

        $updated = $action->execute($warehouse, $request->validated());

        return response()->json([
            'message' => 'Bodega actualizada.',
            'data' => $this->serialize($updated),
        ]);
    }

    /** @return array{id: string, company_id: string, name: string, location: ?string, active: bool} */
    private function serialize(Warehouse $warehouse): array
    {
        return [
            'id' => (string) $warehouse->id,
            'company_id' => (string) $warehouse->company_id,
            'name' => (string) $warehouse->name,
            'location' => $warehouse->location,
            'active' => (bool) $warehouse->active,
        ];
    }
}
