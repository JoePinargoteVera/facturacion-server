<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    public function index(Request $request)
    {
        $limit = min(max((int) $request->query('limit', 200), 1), 500);

        $auditLogs = AuditLog::query()
            ->latest()
            ->limit($limit)
            ->get();

        return ApiResponse::success('Logs de auditoria obtenidos con exito', $auditLogs);
    }
}
