<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Purchase\ReceivePurchaseRequest;
use App\Http\Requests\Purchase\ReturnPurchaseRequest;
use App\Http\Requests\Purchase\StorePurchaseRequest;
use App\Http\Requests\Purchase\UpdatePurchaseRequest;
use App\Http\Resources\PurchaseResource;
use App\Models\Purchase;
use App\Services\PurchaseService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PurchaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = Purchase::query()
            ->when($request->filled('supplier_id'), fn ($query) => $query->where('supplier_id', $request->query('supplier_id')))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->when($request->filled('search'), fn ($query) => $query->where('number', 'like', '%'.$request->query('search').'%'))
            ->with(['supplier.roles', 'warehouse', 'items.product', 'items.tax', 'attachments', 'returns', 'payable'])
            ->latest('issue_date')->limit(250)->get();

        return response()->json(['data' => PurchaseResource::collection($rows)->resolve()]);
    }

    public function store(StorePurchaseRequest $request, PurchaseService $service): JsonResponse
    {
        try {
            $purchase = $service->create((string) $request->user()?->company_id, $request->validated());

            return response()->json(['message' => 'Compra registrada en borrador.', 'data' => (new PurchaseResource($purchase))->resolve()], 201);
        } catch (RuntimeException|QueryException $exception) {
            return response()->json(['message' => $exception instanceof QueryException ? 'Ya existe ese número para el proveedor.' : $exception->getMessage()], 409);
        }
    }

    public function show(Purchase $purchase, PurchaseService $service): JsonResponse
    {
        return response()->json(['data' => (new PurchaseResource($purchase->load($service->relations())))->resolve()]);
    }

    public function update(UpdatePurchaseRequest $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        try {
            $updated = $service->update($purchase, $request->validated());

            return response()->json(['message' => 'Borrador de compra actualizado.', 'data' => (new PurchaseResource($updated))->resolve()]);
        } catch (RuntimeException|QueryException $exception) {
            return response()->json(['message' => $exception instanceof QueryException ? 'Ya existe ese número para el proveedor.' : $exception->getMessage()], 409);
        }
    }

    public function receive(ReceivePurchaseRequest $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        try {
            $received = $service->receive($purchase, $request->validated(), $request->user()?->getAuthIdentifier());

            return response()->json(['message' => 'Compra recibida; inventario y cuenta por pagar actualizados.', 'data' => (new PurchaseResource($received))->resolve()]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function cancel(Request $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        $payload = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:1000']]);
        try {
            $cancelled = $service->cancel($purchase, $payload['reason'], $request->user()?->getAuthIdentifier());

            return response()->json(['message' => 'Compra anulada.', 'data' => (new PurchaseResource($cancelled))->resolve()]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function returnPurchase(ReturnPurchaseRequest $request, Purchase $purchase, PurchaseService $service): JsonResponse
    {
        try {
            $updated = $service->returnItems($purchase, $request->validated(), $request->user()?->getAuthIdentifier());

            return response()->json(['message' => 'Devolución registrada y nota de crédito aplicada.', 'data' => (new PurchaseResource($updated))->resolve()], 201);
        } catch (RuntimeException|QueryException $exception) {
            return response()->json(['message' => $exception instanceof QueryException ? 'El número de devolución ya existe.' : $exception->getMessage()], 409);
        }
    }
}
