<?php

namespace App\Http\Controllers;

use App\Actions\Product\CreateProductAction;
use App\Actions\Product\UpdateProductAction;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Product;
use App\Services\InventoryCostingService;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProductController extends Controller
{
    public function index()
    {
        $products = Product::active()
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'latestPrice', 'latestCost'])
            ->orderBy('name')->get()
            ->map(fn (Product $product) => SerializedData::serializeProduct($product));

        return ApiResponse::success('Productos obtenidos con exito', $products);
    }

    public function create(StoreProductRequest $request, CreateProductAction $action)
    {
        $data = $request->validated();
        $product = $action->execute($data);

        return ApiResponse::success('Producto creado con exito', SerializedData::serializeProduct($product), 201);
    }

    public function show(mixed $id)
    {
        $product = Product::active()
            ->where('id', $id)
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'latestPrice', 'latestCost'])
            ->firstOrFail();

        return ApiResponse::success('Producto obtenido con exito', SerializedData::serializeProduct($product));
    }

    public function inventory(mixed $id)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Inventario obtenido con exito', SerializedData::serializeInventoryData($product));
    }

    public function storeInventoryMovement(mixed $id, Request $request, InventoryCostingService $costingService)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out', 'adjustment'])],
            'quantity' => ['required', 'numeric', 'min:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6'],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'batch' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:255'],
            'movement_date' => ['nullable', 'date'],
            'min_stock' => ['nullable', 'integer', 'min:0'],
            'reserved_stock' => ['nullable', 'integer', 'min:0'],
        ]);

        if ($data['type'] !== 'adjustment' && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages([
                'quantity' => 'La cantidad debe ser mayor a cero.',
            ]);
        }

        $quantity = (int) round((float) $data['quantity']);
        $warehouseId = $data['warehouse_id'] ?? null;
        $context = [
            'batch' => $data['batch'] ?? null,
            'reason' => $data['reason'] ?? null,
            'movement_date' => $data['movement_date'] ?? now(),
            ...array_intersect_key($data, array_flip(['min_stock', 'reserved_stock'])),
        ];

        try {
            match ($data['type']) {
                'in' => $costingService->receive(
                    $product,
                    $quantity,
                    $data['unit_cost'] ?? $product->latestCost?->cost ?? 0,
                    $warehouseId,
                    [
                        ...$context,
                        'cost_source' => isset($data['unit_cost']) ? 'purchase_receipt' : 'legacy_product_cost',
                        'cost_is_estimated' => ! isset($data['unit_cost']),
                    ],
                ),
                'out' => $costingService->issue($product, $quantity, $warehouseId, $context),
                'adjustment' => $costingService->adjust(
                    $product,
                    $quantity,
                    $data['unit_cost'] ?? null,
                    $warehouseId,
                    $context,
                ),
            };
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['quantity' => $exception->getMessage()]);
        }

        return ApiResponse::success('Inventario actualizado con exito', SerializedData::serializeInventoryData($product));
    }

    public function edit(mixed $id, UpdateProductRequest $request, UpdateProductAction $action)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();
        $updatedProduct = $action->execute($product, $request->validated());

        return ApiResponse::success('Producto actualizado con exito', SerializedData::serializeProduct($updatedProduct));
    }

    public function softDelete(mixed $id)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();
        $product->updateOrFail(['active' => false]);

        return ApiResponse::success('Producto eliminado con exito');
    }
}
