<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $limit = min(max((int) $request->query('limit', 200), 1), 500);
        $companyId = $request->user()?->company_id;

        abort_unless($companyId, 403, 'No hay una empresa activa para consultar auditoría.');

        $auditLogs = AuditLog::query()
            ->where('company_id', $companyId)
            ->with(['user' => fn ($query) => $query->where('company_id', $companyId)->select('id', 'name', 'email')])
            ->latest()
            ->limit($limit)
            ->get();

        return ApiResponse::success('Logs de auditoria obtenidos con exito', $auditLogs);
    }
}
