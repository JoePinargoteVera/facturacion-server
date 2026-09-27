<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MobileOverviewService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MobileOverviewController extends Controller
{
    public function __invoke(Request $request, MobileOverviewService $overview): JsonResponse
    {
        return ApiResponse::success('Supervisión móvil', $overview->overview($request->user()));
    }
}
