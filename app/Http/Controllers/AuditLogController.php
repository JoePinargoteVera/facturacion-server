<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Http\Requests\StoreAuditLogRequest;
use App\Http\Requests\UpdateAuditLogRequest;
use Illuminate\Http\Response;

class AuditLogsController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $auditLog = AuditLog::all();
            return response()->json([
                'data' => $auditLog,
                'message' => 'los logs de auditoria se han obtenido correctamente',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Error al obtener los logs de auditoria',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreAuditLogRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(AuditLog $auditLogs)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(AuditLog $auditLogs)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateAuditLogRequest $request, AuditLog $auditLogs)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(AuditLog $auditLogs)
    {
        //
    }
}
