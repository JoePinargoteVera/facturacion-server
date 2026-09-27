<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Cash\CashSessionStatus;
use App\Http\Requests\Cash\StoreCashRegisterRequest;
use App\Http\Resources\CashRegisterResource;
use App\Models\CashRegister;
use Illuminate\Http\JsonResponse;

final class CashRegisterController extends Controller
{
    public function index(): JsonResponse
    {
        $registers = CashRegister::query()->with('warehouse:id,name')
            ->withExists(['sessions as occupied' => fn ($query) => $query
                ->whereIn('status', [CashSessionStatus::Open->value, CashSessionStatus::Closing->value])])
            ->orderByDesc('active')->orderBy('name')->get();

        return response()->json(['data' => CashRegisterResource::collection($registers)->resolve()]);
    }

    public function store(StoreCashRegisterRequest $request): JsonResponse
    {
        $register = CashRegister::query()->create([
            ...$request->validated(),
            'company_id' => $request->user()?->company_id,
            'code' => strtoupper(trim((string) $request->validated('code'))),
        ])->load('warehouse:id,name');

        return response()->json([
            'message' => 'Caja creada.',
            'data' => (new CashRegisterResource($register))->resolve(),
        ], 201);
    }

    public function update(StoreCashRegisterRequest $request, CashRegister $cashRegister): JsonResponse
    {
        abort_unless((string) $cashRegister->company_id === (string) $request->user()?->company_id, 404);
        $data = $request->validated();
        if (($data['active'] ?? true) === false && $cashRegister->sessions()->whereIn('status', [CashSessionStatus::Open->value, CashSessionStatus::Closing->value])->exists()) {
            return response()->json(['message' => 'No se puede desactivar una caja con un turno abierto.'], 409);
        }

        $cashRegister->fill([...$data, 'code' => strtoupper(trim((string) $data['code']))])->save();

        return response()->json([
            'message' => 'Caja actualizada.',
            'data' => (new CashRegisterResource($cashRegister->fresh('warehouse:id,name')))->resolve(),
        ]);
    }
}
