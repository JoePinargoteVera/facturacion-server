<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Reporting\ReportingPeriod;
use App\Http\Requests\Report\AnalyticsReportRequest;
use App\Http\Resources\AnalyticsReportResource;
use App\Services\ReportingService;
use Illuminate\Http\JsonResponse;

final class ReportingController extends Controller
{
    public function analytics(AnalyticsReportRequest $request, ReportingService $service): AnalyticsReportResource
    {
        $filters = $request->validated();

        return new AnalyticsReportResource($service->report(
            (string) $request->user()?->company_id,
            ReportingPeriod::fromFilters($filters),
            $filters,
        ));
    }

    public function dashboard(AnalyticsReportRequest $request, ReportingService $service): JsonResponse
    {
        $filters = $request->validated();

        return response()->json(['data' => $service->dashboard(
            (string) $request->user()?->company_id,
            ReportingPeriod::fromFilters($filters),
            $filters,
        )]);
    }
}
