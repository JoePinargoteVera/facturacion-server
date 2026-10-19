<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Catalog\SaveCompanyCatalog;
use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use App\Http\Requests\Catalog\SaveCostCenterRequest;
use App\Http\Requests\Catalog\SaveExpenseCategoryRequest;
use App\Models\CostCenter;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ExpenseCatalogController extends Controller
{
    public function __construct(private readonly CompanyCatalogStore $catalogs) {}

    public function categories(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalogs->all($this->categoriesDefinition(), $this->companyId($request))]);
    }

    public function storeCategory(SaveExpenseCategoryRequest $request, SaveCompanyCatalog $save): JsonResponse
    {
        return response()->json(['data' => $save->execute($this->categoriesDefinition(), $request->companyId(), $request->validated())], 201);
    }

    public function updateCategory(SaveExpenseCategoryRequest $request, ExpenseCategory $category, SaveCompanyCatalog $save): JsonResponse
    {
        return response()->json(['data' => $save->execute($this->categoriesDefinition(), $request->companyId(), $request->validated(), $category)]);
    }

    public function costCenters(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->catalogs->all($this->centersDefinition(), $this->companyId($request))]);
    }

    public function storeCostCenter(SaveCostCenterRequest $request, SaveCompanyCatalog $save): JsonResponse
    {
        return response()->json(['data' => $save->execute($this->centersDefinition(), $request->companyId(), $request->validated())], 201);
    }

    public function updateCostCenter(SaveCostCenterRequest $request, CostCenter $costCenter, SaveCompanyCatalog $save): JsonResponse
    {
        return response()->json(['data' => $save->execute($this->centersDefinition(), $request->companyId(), $request->validated(), $costCenter)]);
    }

    private function companyId(Request $request): string
    {
        abort_unless($request->user()?->company_id, 403, 'El usuario no tiene una empresa asignada.');

        return (string) $request->user()->company_id;
    }

    private function categoriesDefinition(): CatalogDefinition
    {
        return new CatalogDefinition(ExpenseCategory::class, ['name' => 'asc'], ['active' => true]);
    }

    private function centersDefinition(): CatalogDefinition
    {
        return new CatalogDefinition(CostCenter::class, ['code' => 'asc'], ['active' => true]);
    }
}
