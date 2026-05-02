<?php

namespace App\Http\Controllers;

use App\Actions\Product\CreateProductAction;
use App\Actions\Product\UpdateProductAction;
use App\Models\Product;
use App\Http\Requests\Product\StoreProductRequest;
use App\Http\Requests\Product\UpdateProductRequest;
use App\Support\ApiResponse;
use App\support\SerializedData;

class ProductController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $products = Product::query()
            ->orderBy('name')
            ->get()
            ->map(fn(Product $products) => SerializedData::serializeProduct($products));

        return ApiResponse::success('Productos obtenidos con exito', $products);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(StoreProductRequest $request, CreateProductAction $action)
    {
        $data = $request->validated();
        $product = $action->execute($data);

        return ApiResponse::success('Producto creado con exito', SerializedData::serializeProduct($product));
    }

    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $product = Product::findOrFail($id);

        return ApiResponse::success('producto obtenido con exito', SerializedData::serializeProduct($product));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UpdateProductRequest $request, UpdateProductAction $action, mixed $id)
    {
        $data = $request->validated();
        $product = Product::findOrFail($id);
        $updatedProduct = $action->execute($product, $data);

        return ApiResponse::success('Producto actualizado con exito', SerializedData::serializeProduct($updatedProduct));
    }


    /**
     * Remove the specified resource from storage.
     */
    public function softDelete(mixed $id)
    {
        $product = Product::findOrFail($id);

        $product::Update([
            'is_active' => false
        ]);

        return ApiResponse::success('Producto eliminadocon exito');
    }
}
