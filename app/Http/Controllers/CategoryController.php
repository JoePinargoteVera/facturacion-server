<?php

namespace App\Http\Controllers;

use App\Actions\Category\CreateCategoryAction;
use App\Actions\Category\UpdateCategoryAction;
use App\Http\Requests\Category\StoreCategoryRequest;
use App\Http\Requests\Category\UpdateCategoryRequest;
use App\Models\Category;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function index(Request $request)
    {
        $query = Category::query()
            ->where('active', true)
            ->withCount('products')
            ->orderBy('name');

        if ($request->filled('company_id')) {
            $query->where('company_id', $request->query('company_id'));
        } elseif ($request->user()?->company_id) {
            $query->where('company_id', $request->user()->company_id);
        }

        $categories = $query
            ->get()
            ->map(fn(Category $category) => SerializedData::serializeCategory($category));

        return ApiResponse::success('Categorias obtenidas con exito', $categories);
    }

    public function create(StoreCategoryRequest $request, CreateCategoryAction $action)
    {
        $data = $request->validated();
        $data['company_id'] = $data['company_id'] ?? $request->user()?->company_id;

        $category = $action->execute($data);

        return ApiResponse::success('Categoria creada con exito', SerializedData::serializeCategory($category), 201);
    }

    public function show(mixed $id)
    {
        $category = Category::query()
            ->where('active', true)
            ->withCount('products')
            ->whereKey($id)
            ->firstOrFail();

        return ApiResponse::success('Categoria obtenida con exito', SerializedData::serializeCategory($category));
    }

    public function edit(mixed $id, UpdateCategoryRequest $request, UpdateCategoryAction $action)
    {
        $category = Category::query()
            ->where('active', true)
            ->whereKey($id)
            ->firstOrFail();

        $updatedCategory = $action->execute($category, $request->validated());
        $updatedCategory->loadCount('products');

        return ApiResponse::success('Categoria actualizada con exito', SerializedData::serializeCategory($updatedCategory));
    }

    public function softDelete(mixed $id)
    {
        $category = Category::query()
            ->where('active', true)
            ->whereKey($id)
            ->firstOrFail();

        $category->update(['active' => false]);

        return ApiResponse::success('Categoria eliminada con exito');
    }
}
