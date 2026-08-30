<?php

namespace App\Http\Controllers;

use App\Models\CostCenter;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseCatalogController extends Controller
{
    public function categories(Request $request): JsonResponse
    {
        $rows = ExpenseCategory::query()
            ->where('company_id', $this->companyId($request))
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $payload = $request->validate([
            'name' => ['required', 'string', 'max:120', Rule::unique('expense_categories')->where('company_id', $companyId)],
            'description' => ['nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => ExpenseCategory::query()->create([
            ...$payload,
            'company_id' => $companyId,
            'active' => $payload['active'] ?? true,
        ])], 201);
    }

    public function updateCategory(Request $request, ExpenseCategory $category): JsonResponse
    {
        $companyId = $this->companyId($request);
        $this->ensureTenant($category->company_id, $companyId);
        $payload = $request->validate([
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('expense_categories')->where('company_id', $companyId)->ignore($category)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $category->fill($payload)->save();

        return response()->json(['data' => $category->fresh()]);
    }

    public function costCenters(Request $request): JsonResponse
    {
        $rows = CostCenter::query()
            ->where('company_id', $this->companyId($request))
            ->orderBy('code')
            ->get();

        return response()->json(['data' => $rows]);
    }

    public function storeCostCenter(Request $request): JsonResponse
    {
        $companyId = $this->companyId($request);
        $payload = $request->validate([
            'code' => ['required', 'string', 'max:32', Rule::unique('cost_centers')->where('company_id', $companyId)],
            'name' => ['required', 'string', 'max:120', Rule::unique('cost_centers')->where('company_id', $companyId)],
            'description' => ['nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => CostCenter::query()->create([
            ...$payload,
            'company_id' => $companyId,
            'active' => $payload['active'] ?? true,
        ])], 201);
    }

    public function updateCostCenter(Request $request, CostCenter $costCenter): JsonResponse
    {
        $companyId = $this->companyId($request);
        $this->ensureTenant($costCenter->company_id, $companyId);
        $payload = $request->validate([
            'code' => ['sometimes', 'string', 'max:32', Rule::unique('cost_centers')->where('company_id', $companyId)->ignore($costCenter)],
            'name' => ['sometimes', 'string', 'max:120', Rule::unique('cost_centers')->where('company_id', $companyId)->ignore($costCenter)],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'active' => ['sometimes', 'boolean'],
        ]);
        $costCenter->fill($payload)->save();

        return response()->json(['data' => $costCenter->fresh()]);
    }

    private function companyId(Request $request): string
    {
        $companyId = $request->user()?->company_id;
        abort_unless($companyId, 403, 'El usuario no tiene una empresa asignada.');

        return (string) $companyId;
    }

    private function ensureTenant(mixed $actual, string $expected): void
    {
        if ((string) $actual !== $expected) {
            throw new NotFoundHttpException('Catálogo no encontrado.');
        }
    }
}
