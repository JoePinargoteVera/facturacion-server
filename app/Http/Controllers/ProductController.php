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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProductController extends Controller
{
    public function index()
    {
        $products = Product::active()
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost', 'images'])
            ->orderBy('name')->get()
            ->map(fn (Product $product) => SerializedData::serializeProduct($product));

        return ApiResponse::success('Productos obtenidos con exito', $products);
    }

    public function search(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $limit = (int) ($filters['limit'] ?? 20);

        $products = Product::active()
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum('inventories as stock_total', 'stock')
            ->withSum('inventories as reserved_stock_total', 'reserved_stock')
            ->when($term !== '', function ($query) use ($term): void {
                $like = "%{$term}%";
                $query->where(function ($builder) use ($like): void {
                    $builder->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(sku, ?)) LIKE ?', ['', $like])
                        ->orWhereRaw('LOWER(COALESCE(barcode, ?)) LIKE ?', ['', $like]);
                });
            })
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Product $product): array => SerializedData::serializeProductForSale($product));

        return ApiResponse::success('Productos encontrados', $products);
    }

    public function byBarcode(string $barcode): JsonResponse
    {
        $product = Product::active()
            ->where('barcode', trim($barcode))
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum('inventories as stock_total', 'stock')
            ->withSum('inventories as reserved_stock_total', 'reserved_stock')
            ->firstOrFail();

        return ApiResponse::success('Producto encontrado', SerializedData::serializeProductForSale($product));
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
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost', 'images'])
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
            'type' => ['required', Rule::in(['in', 'out', 'adjustment', 'shrinkage'])],
            'quantity' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6'],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'batch' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'required_if:type,shrinkage', 'string', 'max:255'],
            'movement_date' => ['nullable', 'date'],
            'min_stock' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'reserved_stock' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
        ]);

        $quantity = $data['quantity'];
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
                'shrinkage' => $costingService->shrinkage($product, $quantity, $warehouseId, $context),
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
        try {
            $updatedProduct = $action->execute($product, $request->validated());
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['product' => $exception->getMessage()]);
        }

        return ApiResponse::success('Producto actualizado con exito', SerializedData::serializeProduct($updatedProduct));
    }

    public function softDelete(mixed $id)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();
        $product->updateOrFail(['active' => false]);

        return ApiResponse::success('Producto eliminado con exito');
    }
}
