<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Reporting\ReportingPeriod;
use App\Http\Requests\Report\AnalyticsReportRequest;
use App\Http\Resources\AnalyticsReportResource;
use App\Services\ReportingService;
use App\Services\ReportingExportService;
use Illuminate\Http\Response;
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

    public function export(
        string $format,
        AnalyticsReportRequest $request,
        ReportingService $service,
        ReportingExportService $exportService,
    ): Response {
        $filters = $request->validated();
        $view = (string) ($filters['view'] ?? 'sales');
        unset($filters['view']);
        $report = $service->report(
            (string) $request->user()?->company_id,
            ReportingPeriod::fromFilters($filters),
            $filters,
        );
        $export = $exportService->make(
            $format,
            (string) $request->user()?->company_id,
            $view,
            $report,
        );

        return response($export['contents'], 200, [
            'Content-Type' => $export['mime_type'],
            'Content-Disposition' => 'attachment; filename="'.$export['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
