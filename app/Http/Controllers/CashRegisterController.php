<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Cash\CashSessionStatus;
use App\Http\Requests\Cash\StoreCashRegisterRequest;
use App\Http\Resources\CashRegisterResource;
use App\Models\CashRegister;
use App\Services\CompanyCodeGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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

    public function store(StoreCashRegisterRequest $request, CompanyCodeGenerator $codes): JsonResponse
    {
        $register = DB::transaction(function () use ($request, $codes): CashRegister {
            $data = $request->validated();
            $companyId = (string) $request->user()?->company_id;

            return CashRegister::query()->create([
                ...$data,
                'company_id' => $companyId,
                'code' => filled($data['code'] ?? null)
                    ? strtoupper(trim((string) $data['code']))
                    : $codes->cashRegister($companyId),
            ]);
        })->load('warehouse:id,name');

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

        $cashRegister->fill([
            ...$data,
            'code' => filled($data['code'] ?? null)
                ? strtoupper(trim((string) $data['code']))
                : $cashRegister->code,
        ])->save();

        return response()->json([
            'message' => 'Caja actualizada.',
            'data' => (new CashRegisterResource($cashRegister->fresh('warehouse:id,name')))->resolve(),
        ]);
    }

    public function destroy(Request $request, CashRegister $cashRegister): JsonResponse
    {
        abort_unless((string) $cashRegister->company_id === (string) $request->user()?->company_id, 404);

        return DB::transaction(function () use ($cashRegister): JsonResponse {
            $cashRegister->newQuery()->whereKey($cashRegister->id)->lockForUpdate()->firstOrFail();

            if ($cashRegister->sessions()->exists()
                || DB::table('documents')->where('cash_register_id', $cashRegister->id)->exists()
                || DB::table('pos_suspended_sales')->where('cash_register_id', $cashRegister->id)->exists()) {
                return response()->json([
                    'message' => 'Esta caja tiene actividad registrada. Desactívala para conservar el historial.',
                ], 409);
            }

            $cashRegister->delete();

            return response()->json(['message' => 'Caja eliminada.']);
        });
    }
}
