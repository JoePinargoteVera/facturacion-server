<?php

namespace App\Http\Controllers;

use App\Actions\Inventory\CompleteProductionOrderAction;
use App\Actions\Product\CreateProductAction;
use App\Actions\Product\UpdateProductAction;
use App\Contracts\ObjectStorage;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Services\InventoryCostingService;
use App\Support\ApiResponse;
use App\Support\SerializedData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProductController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $term = trim((string) ($filters['search'] ?? ''));
        $like = '%'.mb_strtolower($term).'%';
        $query = Product::active()
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost', 'images', 'suppliers:partners.id,partners.name'])
            ->when($term !== '', fn ($query) => $query->where(fn ($nested) => $nested
                ->whereRaw('LOWER(name) LIKE ?', [$like])
                ->orWhereRaw('LOWER(COALESCE(sku, ?)) LIKE ?', ['', $like])
                ->orWhereHas('category', fn ($category) => $category->whereRaw('LOWER(name) LIKE ?', [$like]))))
            ->orderBy('name')->orderBy('id');

        $products = $query->paginate((int) ($filters['per_page'] ?? 25));
        $products->setCollection($products->getCollection()->map(
            fn (Product $product) => SerializedData::serializeProduct($product),
        ));

        return ApiResponse::success('Productos obtenidos con exito', $products);
    }

    public function search(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sellable' => ['nullable', 'boolean'],
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', $request->user()?->company_id)],
        ]);
        $term = mb_strtolower(trim((string) ($filters['search'] ?? '')));
        $limit = (int) ($filters['limit'] ?? 20);
        $page = (int) ($filters['page'] ?? 1);
        $warehouseId = $filters['warehouse_id'] ?? null;

        $products = Product::active()
            ->when($filters['sellable'] ?? false, fn ($query) => $query->where('type', '!=', 'raw_material'))
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum($warehouseId
                ? ['inventories as stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as stock_total', 'stock')
            ->withSum($warehouseId
                ? ['inventories as reserved_stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as reserved_stock_total', 'reserved_stock')
            ->withSum(['lots as saleable_lot_stock' => fn ($query) => $query
                ->whereDate('expires_on', '>=', now()->toDateString())
                ->when($warehouseId, fn ($builder) => $builder->where('warehouse_id', $warehouseId))], 'quantity')
            ->when($term !== '', function ($query) use ($term): void {
                $like = "%{$term}%";
                $query->where(function ($builder) use ($like): void {
                    $builder->whereRaw('LOWER(name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(COALESCE(sku, ?)) LIKE ?', ['', $like])
                        ->orWhereRaw('LOWER(COALESCE(barcode, ?)) LIKE ?', ['', $like]);
                });
            })
            ->orderBy('name')
            ->orderBy('id')
            ->skip(($page - 1) * $limit)
            ->limit($limit)
            ->get()
            ->map(fn (Product $product): array => SerializedData::serializeProductForSale($product));

        return ApiResponse::success('Productos encontrados', $products);
    }

    public function byBarcode(string $barcode): JsonResponse
    {
        $filters = request()->validate([
            'warehouse_id' => ['nullable', 'uuid', Rule::exists('warehouses', 'id')->where('company_id', request()->user()?->company_id)],
            'sellable' => ['nullable', 'boolean'],
        ]);
        $warehouseId = $filters['warehouse_id'] ?? null;
        $product = Product::active()
            ->when($filters['sellable'] ?? false, fn ($query) => $query->where('type', '!=', 'raw_material'))
            ->where('barcode', trim($barcode))
            ->with(['baseUnit', 'tax:id,name,percentage,sri_code', 'latestPrice', 'images'])
            ->withSum($warehouseId
                ? ['inventories as stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as stock_total', 'stock')
            ->withSum($warehouseId
                ? ['inventories as reserved_stock_total' => fn ($query) => $query->where('warehouse_id', $warehouseId)]
                : 'inventories as reserved_stock_total', 'reserved_stock')
            ->withSum(['lots as saleable_lot_stock' => fn ($query) => $query
                ->whereDate('expires_on', '>=', now()->toDateString())
                ->when($warehouseId, fn ($builder) => $builder->where('warehouse_id', $warehouseId))], 'quantity')
            ->firstOrFail();

        return ApiResponse::success('Producto encontrado', SerializedData::serializeProductForSale($product));
    }

    public function create(StoreProductRequest $request, CreateProductAction $action, ObjectStorage $storage)
    {
        $data = $request->validated();
        unset($data['image']);
        $path = null;
        try {
            $product = DB::transaction(function () use ($request, $action, $data, $storage, &$path): Product {
                $product = $action->execute($data);
                if ($request->hasFile('image')) {
                    $file = $request->file('image');
                    $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
                    $candidatePath = "products/{$product->company_id}/{$product->id}/".(string) Str::uuid().($extension !== '' ? '.'.$extension : '');
                    $path = $storage->put('public_images', $candidatePath, (string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream');
                    $product->images()->create([
                        'company_id' => $product->company_id,
                        'path' => $path,
                        'alt_text' => $product->name,
                        'is_primary' => true,
                        'sort_order' => 1,
                    ]);
                    $product->load('images');
                }

                return $product;
            });
        } catch (\Throwable $exception) {
            if ($path) {
                $storage->delete('public_images', $path);
            }
            throw $exception;
        }

        return ApiResponse::success('Producto creado con exito', SerializedData::serializeProduct($product), 201);
    }

    public function show(mixed $id)
    {
        $product = Product::active()
            ->where('id', $id)
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost', 'images', 'suppliers:partners.id,partners.name'])
            ->firstOrFail();

        return ApiResponse::success('Producto obtenido con exito', SerializedData::serializeProduct($product));
    }

    public function inventory(mixed $id)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Inventario obtenido con exito', SerializedData::serializeInventoryData($product));
    }

    public function lotTrace(mixed $id, string $lotId, Request $request): JsonResponse
    {
        $product = Product::active()->whereKey($id)->firstOrFail();
        $lot = $product->lots()->whereKey($lotId)->firstOrFail();
        $filters = $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
        $page = (int) ($filters['page'] ?? 1);
        $movements = DB::table('inventory_lot_movements as allocations')
            ->join('inventory_movements as movements', 'movements.id', '=', 'allocations.inventory_movement_id')
            ->leftJoin('purchase_items', 'purchase_items.id', '=', 'movements.reference_id')
            ->leftJoin('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->leftJoin('documents', 'documents.id', '=', 'movements.reference_id')
            ->leftJoin('document_items', 'document_items.id', '=', 'movements.reference_id')
            ->leftJoin('documents as return_documents', 'return_documents.id', '=', 'document_items.document_id')
            ->where('allocations.inventory_lot_id', $lot->id)
            ->select('allocations.id', 'allocations.direction', 'allocations.quantity',
                'movements.movement_date', 'movements.reason', 'movements.reference_id',
                'purchases.number as purchase_number', 'documents.number as document_number',
                'return_documents.number as return_document_number')
            ->orderByDesc('movements.movement_date')->orderByDesc('allocations.id')
            ->paginate(50, ['*'], 'page', $page);

        return ApiResponse::success('Trazabilidad del lote obtenida', [
            'lot' => ['id' => $lot->id, 'batch_code' => $lot->batch_code,
                'expires_on' => $lot->expires_on?->toDateString(), 'quantity' => (string) $lot->quantity],
            'rows' => $movements->getCollection()->map(fn ($movement): array => [
                'id' => $movement->id,
                'direction' => $movement->direction,
                'quantity' => (string) $movement->quantity,
                'movement_date' => $movement->movement_date,
                'source' => $movement->purchase_number ? 'Compra '.$movement->purchase_number
                    : ($movement->document_number ? 'Venta '.$movement->document_number
                        : ($movement->return_document_number ? 'Devolución '.$movement->return_document_number
                            : ($movement->reason ?: 'Movimiento de inventario'))),
                'reference_id' => $movement->reference_id,
            ])->values(),
            'current_page' => $movements->currentPage(),
            'last_page' => $movements->lastPage(),
            'total' => $movements->total(),
        ]);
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
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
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
            'expires_on' => $data['expires_on'] ?? null,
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
            'id' => (string) Str::uuid(),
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
            'outputs.*.batch_code' => ['nullable', 'string', 'max:100'],
            'outputs.*.expires_on' => ['nullable', 'date_format:Y-m-d'],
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
