<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Http\Requests\StoreAuditLogRequest;
use App\Http\Requests\UpdateAuditLogRequest;
use Illuminate\Http\Response;

class AuditLogController extends Controller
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
     * Display the specified resource.
     */
    public function show($table, $id)
    {

    }

}
