<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Reporting\ReportingPeriod;
use App\Http\Requests\Report\AnalyticsReportRequest;
use App\Http\Resources\AnalyticsReportResource;
use App\Services\Reporting\ReportCache;
use App\Services\ReportingExportService;
use App\Services\ReportingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class ReportingController extends Controller
{
    public function __construct(private readonly ReportCache $cache) {}

    public function analytics(AnalyticsReportRequest $request, ReportingService $service): AnalyticsReportResource
    {
        $filters = $request->validated();

        $companyId = (string) $request->user()?->company_id;

        return new AnalyticsReportResource($this->cache->remember(
            'analytics',
            $companyId,
            $filters,
            fn (): array => $service->report(
                $companyId,
                ReportingPeriod::fromFilters($filters),
                $filters,
            ),
        ));
    }

    public function dashboard(AnalyticsReportRequest $request, ReportingService $service): JsonResponse
    {
        $filters = $request->validated();

        $companyId = (string) $request->user()?->company_id;

        return response()->json(['data' => $this->cache->remember(
            'dashboard',
            $companyId,
            $filters,
            fn (): array => $service->dashboard(
                $companyId,
                ReportingPeriod::fromFilters($filters),
                $filters,
            ),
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
        $companyId = (string) $request->user()?->company_id;
        $report = $this->cache->remember(
            'analytics',
            $companyId,
            $filters,
            fn (): array => $service->report(
                $companyId,
                ReportingPeriod::fromFilters($filters),
                $filters,
            ),
        );
        $export = $exportService->make(
            $format,
            $companyId,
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
