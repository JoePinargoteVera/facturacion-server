<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Receivable\AgingReportRequest;
use App\Http\Resources\ReceivableResource;
use App\Models\Receivable;
use App\Services\AgingReportService;
use App\Services\ReceivableService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

final class ReceivableController extends Controller
{
    public function index(AgingReportRequest $request, ReceivableService $service): JsonResponse
    {
        $payload = $request->validated();
        $asOf = isset($payload['as_of'])
            ? CarbonImmutable::parse($payload['as_of'], (string) config('receivables.timezone'))->startOfDay()
            : $service->businessDate();
        $companyId = (string) $request->user()?->company_id;
        $service->refreshStatuses($companyId, $asOf);

        $receivables = Receivable::query()
            ->where('company_id', $companyId)
            ->when($payload['partner_id'] ?? null, fn ($query, $partnerId) => $query->where('partner_id', $partnerId))
            ->when($payload['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with(['partner:id,name,identification', 'document:id,company_id,number,issue_date,currency,status'])
            ->orderBy('due_date')
            ->limit(250)
            ->get();

        return response()->json(['data' => ReceivableResource::collection($receivables)->resolve()]);
    }

    public function aging(AgingReportRequest $request, AgingReportService $service): JsonResponse
    {
        $payload = $request->validated();
        $asOf = isset($payload['as_of'])
            ? CarbonImmutable::parse($payload['as_of'], (string) config('receivables.timezone'))->startOfDay()
            : CarbonImmutable::now((string) config('receivables.timezone'))->startOfDay();

        return response()->json([
            'data' => $service->report(
                (string) $request->user()?->company_id,
                $asOf,
                $payload['partner_id'] ?? null,
            ),
        ]);
    }
}
