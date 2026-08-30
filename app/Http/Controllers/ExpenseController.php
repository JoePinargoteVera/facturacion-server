<?php

namespace App\Http\Controllers;

use App\Http\Requests\Expense\StoreExpensePaymentRequest;
use App\Http\Requests\Expense\StoreExpenseRequest;
use App\Http\Requests\Expense\UpdateExpenseRequest;
use App\Http\Resources\ExpenseResource;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Services\ExpenseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseController extends Controller
{
    public function index(Request $request, ExpenseService $service): JsonResponse
    {
        $companyId = $this->companyId($request);
        $service->refreshOverdue($companyId);
        $query = Expense::query()->where('company_id', $companyId);
        $this->applyFilters($query, $request);

        $expenses = $query->with($service->relations())
            ->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->paginate(min(100, max(1, (int) $request->integer('per_page', 25))));

        return response()->json([
            'data' => ExpenseResource::collection($expenses->getCollection())->resolve($request),
            'meta' => [
                'current_page' => $expenses->currentPage(),
                'last_page' => $expenses->lastPage(),
                'per_page' => $expenses->perPage(),
                'total' => $expenses->total(),
            ],
        ]);
    }

    public function store(StoreExpenseRequest $request, ExpenseService $service): JsonResponse
    {
        try {
            $expense = $service->create(
                $this->companyId($request),
                $request->validated(),
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return (new ExpenseResource($expense))->response()->setStatusCode(201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function show(Request $request, Expense $expense, ExpenseService $service): ExpenseResource
    {
        $this->ensureTenant($expense, $this->companyId($request));

        return new ExpenseResource($expense->load($service->relations()));
    }

    public function update(UpdateExpenseRequest $request, Expense $expense, ExpenseService $service): JsonResponse
    {
        $this->ensureTenant($expense, $this->companyId($request));
        try {
            return (new ExpenseResource($service->update($expense, $request->validated())))->response();
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function pay(StoreExpensePaymentRequest $request, Expense $expense, ExpenseService $service): JsonResponse
    {
        $this->ensureTenant($expense, $this->companyId($request));
        try {
            $service->addPayment(
                $expense,
                $request->validated(),
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return (new ExpenseResource($expense->fresh($service->relations())))->response()->setStatusCode(201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function reversePayment(
        Request $request,
        Expense $expense,
        ExpensePayment $payment,
        ExpenseService $service,
    ): JsonResponse {
        $this->ensureTenant($expense, $this->companyId($request));
        if ((string) $payment->company_id !== (string) $expense->company_id || (string) $payment->expense_id !== (string) $expense->id) {
            throw new NotFoundHttpException('Pago no encontrado.');
        }
        $payload = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $updated = $service->reversePayment(
                $expense,
                $payment,
                (string) $payload['reason'],
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return (new ExpenseResource($updated))->response();
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function cancel(Request $request, Expense $expense, ExpenseService $service): JsonResponse
    {
        $this->ensureTenant($expense, $this->companyId($request));
        $payload = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        try {
            $cancelled = $service->cancel(
                $expense,
                (string) $payload['reason'],
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return (new ExpenseResource($cancelled))->response();
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function summary(Request $request, ExpenseService $service): JsonResponse
    {
        $companyId = $this->companyId($request);
        $service->refreshOverdue($companyId);
        $groupBy = (string) $request->query('group_by', 'category');
        abort_unless(in_array($groupBy, ['category', 'supplier', 'period'], true), 422, 'Agrupación inválida.');

        $query = Expense::query()
            ->where('expenses.company_id', $companyId)
            ->where('expenses.status', '!=', 'cancelled');
        $this->applyFilters($query, $request, 'expenses.');

        $totals = (clone $query)
            ->selectRaw('COALESCE(SUM(expenses.total), 0) as accrued')
            ->selectRaw('COALESCE(SUM(expenses.paid_amount), 0) as paid')
            ->selectRaw('COALESCE(SUM(expenses.balance), 0) as balance')
            ->selectRaw("COALESCE(SUM(CASE WHEN expenses.status = 'overdue' THEN expenses.balance ELSE 0 END), 0) as overdue")
            ->first();

        if ($groupBy === 'category') {
            $query->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id');
            $dimensionId = 'expenses.expense_category_id';
            $dimensionName = 'expense_categories.name';
        } elseif ($groupBy === 'supplier') {
            $query->leftJoin('partners', 'partners.id', '=', 'expenses.partner_id');
            $dimensionId = 'expenses.partner_id';
            $dimensionName = "COALESCE(partners.name, 'Sin proveedor')";
        } else {
            $expression = DB::connection()->getDriverName() === 'sqlite'
                ? "strftime('%Y-%m', expenses.expense_date)"
                : "to_char(expenses.expense_date, 'YYYY-MM')";
            $dimensionId = $expression;
            $dimensionName = $expression;
        }

        $rows = $query
            ->selectRaw("{$dimensionId} as dimension_id")
            ->selectRaw("{$dimensionName} as dimension_name")
            ->selectRaw('SUM(expenses.total) as accrued')
            ->selectRaw('SUM(expenses.paid_amount) as paid')
            ->selectRaw('SUM(expenses.balance) as balance')
            ->groupByRaw("{$dimensionId}, {$dimensionName}")
            ->orderBy('dimension_name');

        return response()->json([
            'data' => $rows->get()->map(fn ($row) => [
                'id' => $row->dimension_id,
                'label' => $row->dimension_name,
                'accrued' => (float) $row->accrued,
                'paid' => (float) $row->paid,
                'balance' => (float) $row->balance,
            ])->values(),
            'totals' => [
                'accrued' => (float) ($totals?->accrued ?? 0),
                'paid' => (float) ($totals?->paid ?? 0),
                'balance' => (float) ($totals?->balance ?? 0),
                'overdue' => (float) ($totals?->overdue ?? 0),
            ],
        ]);
    }

    private function applyFilters(Builder $query, Request $request, string $prefix = ''): void
    {
        $query
            ->when($request->filled('status'), fn (Builder $builder) => $builder->where($prefix.'status', $request->query('status')))
            ->when($request->filled('category_id'), fn (Builder $builder) => $builder->where($prefix.'expense_category_id', $request->query('category_id')))
            ->when($request->filled('partner_id'), fn (Builder $builder) => $builder->where($prefix.'partner_id', $request->query('partner_id')))
            ->when($request->filled('date_from'), fn (Builder $builder) => $builder->whereDate($prefix.'expense_date', '>=', $request->query('date_from')))
            ->when($request->filled('date_to'), fn (Builder $builder) => $builder->whereDate($prefix.'expense_date', '<=', $request->query('date_to')))
            ->when($request->filled('search'), function (Builder $builder) use ($request, $prefix): void {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $request->query('search')).'%';
                $builder->where(function (Builder $nested) use ($term, $prefix): void {
                    $nested->where($prefix.'description', 'like', $term)
                        ->orWhere($prefix.'reference_number', 'like', $term);
                });
            });
    }

    private function companyId(Request $request): string
    {
        $companyId = $request->user()?->company_id;
        abort_unless($companyId, 403, 'El usuario no tiene una empresa asignada.');

        return (string) $companyId;
    }

    private function ensureTenant(Expense $expense, string $companyId): void
    {
        if ((string) $expense->company_id !== $companyId) {
            throw new NotFoundHttpException('Gasto no encontrado.');
        }
    }
}
