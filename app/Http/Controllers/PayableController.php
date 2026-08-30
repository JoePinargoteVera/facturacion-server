<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Payable\AgingReportRequest;
use App\Http\Resources\PayableResource;
use App\Models\Payable;
use App\Services\PayableAgingService;
use App\Services\PayableService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

final class PayableController extends Controller
{
    public function index(AgingReportRequest $request, PayableService $service): JsonResponse
    {
        $payload = $request->validated();
        $companyId = (string) $request->user()?->company_id;
        $asOf = isset($payload['as_of']) ? CarbonImmutable::parse($payload['as_of'])->startOfDay() : $service->businessDate();
        $service->refreshStatuses($companyId, $asOf);
        $rows = Payable::query()->where('company_id', $companyId)
            ->when($payload['partner_id'] ?? null, fn ($query, $id) => $query->where('partner_id', $id))
            ->when($payload['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(($payload['source'] ?? null) === 'purchase', fn ($query) => $query->whereNotNull('purchase_id'))
            ->when(($payload['source'] ?? null) === 'expense', fn ($query) => $query->whereNotNull('expense_id'))
            ->with(['partner:id,name,identification', 'purchase:id,company_id,number', 'expense:id,company_id,reference_number,description'])
            ->orderBy('due_date')->limit(500)->get();

        return response()->json(['data' => PayableResource::collection($rows)->resolve()]);
    }

    public function aging(AgingReportRequest $request, PayableAgingService $service): JsonResponse
    {
        $payload = $request->validated();
        $asOf = isset($payload['as_of']) ? CarbonImmutable::parse($payload['as_of'])->startOfDay() : CarbonImmutable::today();

        return response()->json(['data' => $service->report(
            (string) $request->user()?->company_id, $asOf, $payload['partner_id'] ?? null, $payload['source'] ?? null,
        )]);
    }
}
