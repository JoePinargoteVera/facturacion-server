<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\UnitOfMeasure;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;

final class UnitOfMeasureController extends Controller
{
    public function index(): JsonResponse
    {
        $units = UnitOfMeasure::query()
            ->where('active', true)
            ->orderBy('dimension')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'symbol', 'dimension', 'decimal_precision', 'active']);

        return ApiResponse::success('Unidades de medida obtenidas con éxito', $units);
    }
}
