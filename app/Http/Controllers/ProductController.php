<?php

namespace App\Http\Controllers;

use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Support\ApiResponse;
use App\support\SerializedData;
use App\Actions\Product\CreateProductAction;
use App\Actions\Product\UpdateProductAction;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    public function storeInventoryMovement(mixed $id, Request $request)
    {
        $product = Product::active()->where('id', $id)->firstOrFail();

        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out', 'adjustment'])],
            'quantity' => ['required', 'numeric', 'min:0'],
            'warehouse_id' => ['nullable', 'uuid', 'exists:warehouses,id'],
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

        DB::transaction(function () use ($product, $data) {
            $warehouseId = $data['warehouse_id'] ?? null;

            /** @var Inventory $inventory */
            $inventory = Inventory::query()
                ->where('product_id', $product->id)
                ->where('warehouse_id', $warehouseId)
                ->lockForUpdate()
                ->first();

            if (! $inventory) {
                $inventory = Inventory::query()->create([
                    'product_id' => $product->id,
                    'warehouse_id' => $warehouseId,
                    'stock' => 0,
                    'reserved_stock' => 0,
                    'min_stock' => null,
                ]);
            }

            $quantity = (int) round((float) $data['quantity']);
            $nextStock = match ($data['type']) {
                'in' => $inventory->stock + $quantity,
                'out' => $inventory->stock - $quantity,
                'adjustment' => $quantity,
            };

            $reservedStock = array_key_exists('reserved_stock', $data)
                ? (int) $data['reserved_stock']
                : $inventory->reserved_stock;

            if ($nextStock < 0) {
                throw ValidationException::withMessages([
                    'quantity' => 'No puedes retirar mas stock del disponible.',
                ]);
            }

            if ($reservedStock > $nextStock) {
                throw ValidationException::withMessages([
                    'reserved_stock' => 'El stock reservado no puede superar el stock total.',
                ]);
            }

            $inventory->fill([
                'stock' => $nextStock,
                'reserved_stock' => $reservedStock,
                'min_stock' => array_key_exists('min_stock', $data)
                    ? $data['min_stock']
                    : $inventory->min_stock,
            ]);
            $inventory->save();

            InventoryMovement::query()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouseId,
                'type' => $data['type'],
                'quantity' => $quantity,
                'batch' => $data['batch'] ?? null,
                'reason' => $data['reason'] ?? null,
                'movement_date' => $data['movement_date'] ?? now(),
            ]);
        });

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
