<?php

namespace App\Http\Controllers;

use App\Models\ExpenseRecurrence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseRecurrenceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $companyId = $request->user()?->company_id;
        abort_unless($companyId, 403);

        return response()->json(['data' => ExpenseRecurrence::query()
            ->where('company_id', $companyId)
            ->with(['category:id,name', 'partner:id,name', 'costCenter:id,code,name'])
            ->orderBy('next_run_date')
            ->get()]);
    }

    public function cancel(Request $request, ExpenseRecurrence $recurrence): JsonResponse
    {
        if (! $request->user()?->company_id || (string) $recurrence->company_id !== (string) $request->user()->company_id) {
            throw new NotFoundHttpException('Recurrencia no encontrada.');
        }
        $recurrence->forceFill([
            'active' => false,
            'cancelled_at' => now(),
            'cancelled_by' => $request->user()->getAuthIdentifier(),
        ])->save();

        return response()->json(['data' => $recurrence->fresh()]);
    }
}
