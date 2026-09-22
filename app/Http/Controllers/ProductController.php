<?php

namespace App\Http\Controllers;

use App\Actions\Product\CreateProductAction;
use App\Actions\Inventory\CompleteProductionOrderAction;
use App\Actions\Product\UpdateProductAction;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Services\InventoryCostingService;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
        ]);
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $limit = (int) ($filters['limit'] ?? 20);
        $warehouseId = $filters['warehouse_id'] ?? null;

        $products = Product::active()
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum($warehouseId
                ? ['inventories as stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as stock_total', 'stock')
            ->withSum($warehouseId
                ? ['inventories as reserved_stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as reserved_stock_total', 'reserved_stock')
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
        $warehouseId = request()->validate([
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', request()->user()?->company_id)],
        ])['warehouse_id'] ?? null;
        $product = Product::active()
            ->where('barcode', trim($barcode))
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum($warehouseId
                ? ['inventories as stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as stock_total', 'stock')
            ->withSum($warehouseId
                ? ['inventories as reserved_stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as reserved_stock_total', 'reserved_stock')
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
            'type' => ['required', Rule::in(['in', 'out', 'adjustment', 'shrinkage', 'transfer'])],
            'quantity' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6'],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'source_warehouse_id' => ['nullable', 'uuid', 'required_if:type,transfer', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'destination_warehouse_id' => ['nullable', 'uuid', 'required_if:type,transfer', 'different:source_warehouse_id', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'batch' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'required_if:type,shrinkage', 'string', 'max:255'],
            'movement_date' => ['nullable', 'date'],
            'min_stock' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'reserved_stock' => ['nullable', 'numeric', 'decimal:0,6', 'min:0'],
            'production_order_id' => ['nullable', 'uuid', Rule::exists('production_orders', 'id')->where('product_id', $id)],
        ]);

        if ($data['type'] === 'transfer' && (float) $data['quantity'] <= 0) {
            throw ValidationException::withMessages(['quantity' => 'La cantidad del traspaso debe ser mayor que cero.']);
        }

        $quantity = $data['quantity'];
        $warehouseId = $data['warehouse_id'] ?? null;
        $context = [
            'batch' => $data['batch'] ?? null,
            'production_order_id' => $data['production_order_id'] ?? null,
            'reason' => $data['reason'] ?? null,
            'movement_date' => $data['movement_date'] ?? now(),
            ...array_intersect_key($data, array_flip(['min_stock', 'reserved_stock'])),
        ];

        try {
            match ($data['type']) {
                'transfer' => $costingService->transfer(
                    $product,
                    $quantity,
                    $data['source_warehouse_id'],
                    $data['destination_warehouse_id'],
                    $data['reason'] ?? null,
                ),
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

    public function transferInventory(mixed $id, Request $request, InventoryCostingService $costingService)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();
        $data = $request->validate([
            'source_warehouse_id' => ['required', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'destination_warehouse_id' => ['required', 'uuid', 'different:source_warehouse_id', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $costingService->transfer(
            $product,
            $data['quantity'],
            $data['source_warehouse_id'],
            $data['destination_warehouse_id'],
            $data['reason'] ?? null,
        );

        return ApiResponse::success('Inventario traspasado correctamente', SerializedData::serializeInventoryData($product));
    }

    public function createProductionOrder(mixed $id, Request $request)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        if (! $product->canBeTransformationSource()) {
            throw ValidationException::withMessages(['product' => 'El producto debe ser una materia prima inventariable.']);
        }

        $data = $request->validate([
            'available_quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0'],
            'order_number' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['draft', 'in_progress'])],
            'started_at' => ['nullable', 'date'],
            'completed_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $available = $product->inventories()->sum('stock');
        if ((float) $data['available_quantity'] > (float) $available) {
            throw ValidationException::withMessages(['available_quantity' => 'La cantidad supera el stock disponible.']);
        }

        $order = ProductionOrder::query()->create([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'company_id' => $product->company_id,
            'product_id' => $product->id,
            'created_by' => $request->user()->id,
            'order_number' => $data['order_number'] ?? ('AJT-'.now()->format('YmdHis')),
            'available_quantity' => $data['available_quantity'],
            'produced_quantity' => '0',
            'status' => $data['status'] ?? 'in_progress',
            'started_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return ApiResponse::success('Orden de producción creada con exito', SerializedData::serializeProductionOrder($order), 201);
    }

    public function productionOrders(mixed $id)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        $orders = $product->productionOrders()
            ->with(['product:id,name,sku', 'createdBy:id,name,email'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($order) => SerializedData::serializeProductionOrder($order));

        return ApiResponse::success('Ordenes de producción obtenidas con exito', $orders);
    }

    public function multipleStoreInventoryMovementByProductionOrder(mixed $id, Request $request, InventoryCostingService $costingService)
    {
        $productionOrder = ProductionOrder::where('product_id', $id)->where('status', 'in_progress')->firstOrFail();
        // $product = Product::active()->where('id', $id)->firstOrFail();

        $data = $request->validate([
            'movements' => ['required', 'array'],
            'movements.*.type' => ['required', Rule::in(['in', 'out', 'adjustment', 'shrinkage'])],
            'movements.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'min:0'],
            'movements.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'decimal:0,6'],
            'movements.*.warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'movements.*.batch' => ['nullable', 'string', 'max:100'],
            'movements.*.reason' => ['nullable', 'required_if:movements.*.type,shrinkage', 'string', 'max:255'],
            'movements.*.movement_date' => ['nullable', 'date'],

        ]);

        foreach ($data['movements'] as $movement) {
            $movement['production_order_id'] = $productionOrder->id;
            $this->storeInventoryMovement($id, new Request($movement), $costingService);
        }

        return ApiResponse::success('Movimientos de inventario procesados con exito');

    }

    public function completeProductionOrder(mixed $id, Request $request, CompleteProductionOrderAction $action): JsonResponse
    {
        $order = ProductionOrder::query()->where('id', $id)->firstOrFail();
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
            'quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0'],
            'outputs' => ['required', 'array', 'min:1'],
            'outputs.*.product_id' => ['required', 'uuid', Rule::exists('products', 'id')->where('company_id', $request->user()?->company_id)],
            'outputs.*.quantity' => ['required', 'numeric', 'decimal:0,6', 'gt:0'],
        ]);

        try {
            $completed = $action->execute($order, $data, (string) $request->user()->id);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['transformation' => $exception->getMessage()]);
        }

        return ApiResponse::success('Transformación completada con éxito', SerializedData::serializeProductionOrder($completed));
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
