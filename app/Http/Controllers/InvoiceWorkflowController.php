<?php

namespace App\Http\Controllers;

use App\Actions\CreateInvoiceAction;
use App\Actions\IssueInvoiceAction;
use App\Http\Requests\Invoice\StoreInvoiceRequest;
use App\Models\Document;
use App\Services\SriService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

class InvoiceWorkflowController extends Controller
{
    public function store(
        StoreInvoiceRequest $request,
        CreateInvoiceAction $createInvoiceAction,
        IssueInvoiceAction $issueInvoiceAction
    ): JsonResponse {
        try {
            $payload = $request->validated();
            $issueNow = (bool) ($payload['issue_now'] ?? true);
            unset($payload['issue_now']);

            $document = $createInvoiceAction->execute($payload);

            if ($issueNow) {
                $document = $issueInvoiceAction->execute($document);
            } else {
                $document->load(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);
            }

            return response()->json([
                'message' => $issueNow
                    ? 'Factura creada y enviada a flujo SRI.'
                    : 'Factura creada en estado borrador.',
                'data' => $this->serializeDocument($document),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'No se pudo crear/procesar la factura.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function issue(Document $document, IssueInvoiceAction $issueInvoiceAction): JsonResponse
    {
        try {
            $processed = $issueInvoiceAction->execute($document);

            return response()->json([
                'message' => 'Proceso SRI ejecutado.',
                'data' => $this->serializeDocument($processed),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'No se pudo ejecutar el proceso SRI.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Document $document): JsonResponse
    {
        $document->load(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);

        return response()->json([
            'data' => $this->serializeDocument($document),
        ]);
    }

    public function xml(Document $document, Request $request, SriService $sriService)
    {
        $document->load(['company', 'partner', 'items.tax', 'items.product']);

        $xml = $sriService->generateXml($document);

        $signed = filter_var((string) $request->query('signed', '0'), FILTER_VALIDATE_BOOL);
        if ($signed) {
            $xml = $sriService->signXml($document, $xml);
        }

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    private function serializeDocument(Document $document): array
    {
        return [
            'id' => $document->id,
            'company_id' => $document->company_id,
            'partner_id' => $document->partner_id,
            'type' => $document->type,
            'number' => $document->number,
            'establishment' => $document->establishment,
            'emission_point' => $document->emission_point,
            'access_key' => $document->access_key,
            'status' => $document->status,
            'sri_status' => $document->sri_status,
            'subtotal' => (float) $document->subtotal,
            'tax_total' => (float) $document->tax_total,
            'total' => (float) $document->total,
            'currency' => $document->currency,
            'issue_date' => optional($document->issue_date)->toDateString(),
            'sri_authorization_date' => optional($document->sri_authorization_date)->toDateTimeString(),
            'sri_response' => $document->sri_response,
            'company' => $document->company ? [
                'id' => $document->company->id,
                'name' => $document->company->name,
                'ruc' => $document->company->ruc,
                'environment' => $document->company->environment,
            ] : null,
            'partner' => $document->partner ? [
                'id' => $document->partner->id,
                'name' => $document->partner->name,
                'identification_type' => $document->partner->identification_type,
                'identification' => $document->partner->identification,
            ] : null,
            'items' => $document->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'subtotal' => (float) $item->subtotal,
                'tax' => $item->tax ? [
                    'id' => $item->tax->id,
                    'name' => $item->tax->name,
                    'percentage' => (float) $item->tax->percentage,
                    'sri_code' => $item->tax->sri_code,
                ] : null,
            ])->values()->all(),
            'sri_logs' => $document->sriLogs->map(fn ($log) => [
                'id' => $log->id,
                'step' => $log->step,
                'status' => $log->status,
                'created_at' => optional($log->created_at)->toDateTimeString(),
            ])->values()->all(),
            'created_at' => optional($document->created_at)->toDateTimeString(),
            'updated_at' => optional($document->updated_at)->toDateTimeString(),
        ];
    }
}
